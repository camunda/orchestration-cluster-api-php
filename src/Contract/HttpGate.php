<?php

declare(strict_types=1);

namespace Camunda\Orchestration\Contract;

/**
 * The HTTP permit gate (`Http_Gate_State` in the Ada contract, the JS
 * `BackpressureManager` knobs). It bounds how many initiating RPCs may be in the air; it is
 * independent of the worker's {@see SlotState}, and job commands never go through it.
 *
 * Starts unlimited. The first backpressure signal bootstraps it to `bootstrap` permits,
 * then each signal scales down (soft, or severe after `severeThreshold` in a row). Healthy
 * signals grow it back and, after `unlimitedAfterMs` of sustained health, return it to
 * unlimited. Leaving and re-entering unlimited bumps `generation`. Each recovery interval
 * judges the window of outcomes since the last check by its backpressure ratio, so a sparse
 * trickle of signals between successes does not keep the gate throttled. Time is an
 * argument; waiter queues and sleeping stay in the caller.
 *
 * Every transition works on a copy and returns it; the receiver never changes.
 *
 * @internal
 */
final class HttpGate
{
    private const SLOT_MAX = 10000;
    private const GENERATION_MAX = 1000000000;
    private const GATE_MS_MAX = 1000000000;
    private const WINDOW_MAX = 1000000;
    private const MIN_RATIO_SAMPLES = 10;
    private const LOW_RATIO_PERCENT = 10;
    private const WINDOW_IDLE_RESET_MS = 10000;

    public bool $observeOnly = false;
    public bool $unlimited = true;
    public int $permitsMax = 16;
    public int $inFlight = 0;
    public int $carried = 0;
    public int $floor = 1;
    public int $bootstrap = 16;
    public int $softNum = 7;
    public int $softDen = 10;
    public int $severeNum = 1;
    public int $severeDen = 2;
    public int $growNum = 3;
    public int $growDen = 2;
    public bool $growEnabled = true;
    public int $severeThreshold = 3;
    public int $consecutive = 0;
    /** @var 'healthy'|'soft'|'severe' */
    public string $severity = 'healthy';
    public int $lastEventMs = 0;
    public int $lastRecoverMs = 0;
    public int $healthySinceMs = 0;
    public bool $hasHealthySince = false;
    public int $recoveryIntervalMs = 1000;
    public int $recoveryStep = 1;
    public int $decayQuietMs = 2000;
    public int $unlimitedAfterMs = 30000;
    public bool $unlimitedImmediate = false;
    public int $generation = 0;
    /** Outcomes in the current recovery window (Rust SDK #203 rules). */
    public int $windowBackpressure = 0;
    public int $windowHealthy = 0;
    public int $lastOutcomeMs = 0;
    public bool $hasLastOutcome = false;

    public static function make(bool $observeOnly = false): self
    {
        $gate = new self();
        $gate->observeOnly = $observeOnly;

        return $gate;
    }

    /** `0` while unlimited. */
    public function permitsMaxOrZero(): int
    {
        return $this->unlimited ? 0 : $this->permitsMax;
    }

    /**
     * @return array{bool, PermitToken, self} Whether a permit was taken, its token, and the next gate.
     */
    public function acquire(): array
    {
        $g = clone $this;
        $total = $g->inFlight + $g->carried;
        if ($g->observeOnly || $g->unlimited) {
            $acquired = $total < self::SLOT_MAX;
            if ($acquired) {
                ++$g->carried;
            }
        } else {
            $acquired = $total < $g->permitsMax;
            if ($acquired) {
                ++$g->inFlight;
            }
        }

        return [$acquired, new PermitToken($acquired, $g->generation), $g];
    }

    /**
     * Release the permit `$token` names. A token that is not counted is a no-op.
     *
     * @return array{PermitToken, self} The spent token, and the next gate.
     */
    public function release(PermitToken $token): array
    {
        $g = clone $this;
        if ($token->counted) {
            if ($g->unlimited || $token->generation !== $g->generation) {
                $g->carried = max(0, $g->carried - 1);
            } elseif ($g->inFlight > 0) {
                --$g->inFlight;
            } elseif ($g->carried > 0) {
                --$g->carried;
            }
        }

        return [new PermitToken(false, $token->generation), $g];
    }

    public function onBackpressure(int $nowMs): self
    {
        $g = clone $this;
        // A signal after a long silence while unlimited is a fresh episode, not a trickle.
        if ($g->unlimited && $g->hasHealthySince
            && self::elapsedMs($nowMs, $g->lastEventMs) >= $g->unlimitedAfterMs) {
            $g->clearHealthySince();
        }
        $g->beginOutcome($nowMs);
        $g->lastEventMs = $nowMs;
        ++$g->consecutive;
        $g->countOutcome(true);
        $g->judgeUnlimitedWindow($nowMs);
        if ($g->consecutive > 1 || $g->consecutive >= $g->severeThreshold) {
            $g->clearHealthySince();
        }
        if (!$g->observeOnly && $g->unlimited && !$g->hasHealthySince) {
            $g->permitsMax = $g->bootstrap;
            $g->unlimited = false;
            ++$g->generation;
            $g->windowBackpressure = 0;
            $g->windowHealthy = 0;
        }
        if ($g->consecutive >= $g->severeThreshold) {
            $g->severity = 'severe';
            if ($g->observeOnly || $g->unlimited) {
                return $g;
            }
            $next = self::scaleDown($g->permitsMax, $g->severeNum, $g->severeDen);
        } else {
            // A trickle signal while the sustained-health clock runs is judged by the window.
            if ($g->severity === 'healthy' && !$g->hasHealthySince) {
                $g->severity = 'soft';
            }
            if ($g->observeOnly || $g->unlimited || $g->severity === 'healthy' || $g->hasHealthySince) {
                return $g;
            }
            $next = self::scaleDown($g->permitsMax, $g->softNum, $g->softDen);
        }
        $next = max($next, $g->floor);
        if ($next < $g->permitsMax) {
            $kept = min($g->inFlight, $next);
            $g->carried += $g->inFlight - $kept;
            $g->inFlight = $kept;
            $g->permitsMax = $next;
        }

        return $g;
    }

    public function onHealthy(int $nowMs): self
    {
        $g = clone $this;
        $g->beginOutcome($nowMs);
        $g->consecutive = 0;
        if (!$g->unlimited || $g->hasHealthySince) {
            $g->countOutcome(false);
        }
        $g->judgeUnlimitedWindow($nowMs);
        $g->maybeRecover($nowMs);

        return $g;
    }

    /** Capped at its floor. */
    public function atFloor(): bool
    {
        return !$this->unlimited && $this->permitsMax === $this->floor;
    }

    /**
     * The wait before the next initiating call while the gate is at its floor and calls keep
     * getting backpressure (`Gate_Floor_Backoff`): doubles from `$baseMs` to `$capMs`, equal
     * jitter as a range. `[0, 0]` otherwise.
     *
     * @return array{int, int} `[minMs, maxMs]`
     */
    public function floorBackoff(int $baseMs = 25, int $capMs = 2000): array
    {
        if (!$this->atFloor() || $this->consecutive <= 0) {
            return [0, 0];
        }
        $d = Retry::retryDelayMs(min($this->consecutive, 100), $baseMs, $capMs);

        return [$d - intdiv($d, 2), $d];
    }

    /**
     * Report one call outcome on its class (`Route_Outcome`). Only `activation` changes the
     * gate; `initiation` belongs to the caller and `exempt` goes nowhere.
     *
     * @param 'activation'|'initiation'|'exempt' $class
     * @return array{'httpGate'|'caller'|'none', self}
     */
    public function routeOutcome(string $class, int $status, int $nowMs): array
    {
        if ($class === 'initiation') {
            return ['caller', $this];
        }
        if ($class === 'exempt') {
            return ['none', $this];
        }
        if ($status >= 200 && $status <= 299) {
            return ['httpGate', $this->onHealthy($nowMs)];
        }
        if (Retry::isBackpressureStatus($status)) {
            return ['httpGate', $this->onBackpressure($nowMs)];
        }

        return ['httpGate', $this];
    }

    private function clearHealthySince(): void
    {
        $this->hasHealthySince = false;
        $this->healthySinceMs = 0;
    }

    /** Count one outcome; halve both counters first when either is full, keeping the ratio. */
    private function countOutcome(bool $backpressure): void
    {
        if ($this->windowBackpressure === self::WINDOW_MAX || $this->windowHealthy === self::WINDOW_MAX) {
            $this->windowBackpressure = intdiv($this->windowBackpressure, 2);
            $this->windowHealthy = intdiv($this->windowHealthy, 2);
        }
        if ($backpressure) {
            ++$this->windowBackpressure;
        } else {
            ++$this->windowHealthy;
        }
    }

    /**
     * Judge the window ending at this check; resets it when sampled.
     *
     * @return array{bool, bool} `[sampled, low]`
     */
    private function judgeWindow(): array
    {
        $bp = $this->windowBackpressure;
        $total = $bp + $this->windowHealthy;
        $sampled = $total >= self::MIN_RATIO_SAMPLES;
        if ($sampled) {
            $this->windowBackpressure = 0;
            $this->windowHealthy = 0;
        }

        return [$sampled, $sampled && $bp * 100 < $total * self::LOW_RATIO_PERCENT];
    }

    /** Stamp an outcome; drop a carried window after an idle gap. */
    private function beginOutcome(int $nowMs): void
    {
        if ($this->hasLastOutcome && self::elapsedMs($nowMs, $this->lastOutcomeMs) > self::WINDOW_IDLE_RESET_MS) {
            if ($this->windowBackpressure > 0) {
                $this->clearHealthySince();
            }
            $this->windowBackpressure = 0;
            $this->windowHealthy = 0;
        }
        $this->lastOutcomeMs = $nowMs;
        $this->hasLastOutcome = true;
    }

    private function judgeUnlimitedWindow(int $nowMs): void
    {
        if ($this->observeOnly || !$this->unlimited || !$this->hasHealthySince) {
            return;
        }
        if (self::elapsedMs($nowMs, $this->lastRecoverMs) < $this->recoveryIntervalMs) {
            return;
        }
        $this->lastRecoverMs = $nowMs;
        [$sampled, $low] = $this->judgeWindow();
        if ($sampled && !$low) {
            $this->clearHealthySince();
        }
    }

    private function grown(bool $withMultiplier): int
    {
        $grown = min(self::SLOT_MAX, $this->permitsMax + $this->recoveryStep);
        if ($withMultiplier && $this->growEnabled) {
            $grown = max($grown, self::scaleUp($this->permitsMax, $this->growNum, $this->growDen));
        }

        return $grown;
    }

    private function maybeRecover(int $nowMs): void
    {
        if ($this->observeOnly || $this->unlimited) {
            return;
        }
        if (self::elapsedMs($nowMs, $this->lastRecoverMs) < $this->recoveryIntervalMs) {
            return;
        }
        $this->lastRecoverMs = $nowMs;
        [$sampled, $low] = $this->judgeWindow();
        $worsening = $sampled && !$low;
        if ($worsening) {
            $this->clearHealthySince();
            if ($this->severity === 'healthy') {
                $this->severity = 'soft';
            }
        }
        $quiet = self::elapsedMs($nowMs, $this->lastEventMs) > $this->decayQuietMs && $this->windowBackpressure === 0;
        if (($quiet || $low) && !$worsening) {
            if ($this->severity === 'severe') {
                $this->severity = 'soft';
            } elseif ($this->severity === 'soft') {
                $this->severity = 'healthy';
            }
            if ($this->severity === 'healthy') {
                $this->consecutive = 0;
                if (!$this->hasHealthySince) {
                    $this->hasHealthySince = true;
                    $this->healthySinceMs = $nowMs;
                }
            }
        }
        if ($this->severity === 'healthy') {
            if ($this->windowBackpressure > 0) {
                return;
            }
            if ($this->hasHealthySince
                && $this->generation <= self::GENERATION_MAX - 2
                && ($this->unlimitedImmediate || self::elapsedMs($nowMs, $this->healthySinceMs) >= $this->unlimitedAfterMs)) {
                $this->carried += $this->inFlight;
                $this->inFlight = 0;
                ++$this->generation;
                $this->unlimited = true;
                $this->windowBackpressure = 0;
                $this->windowHealthy = 0;

                return;
            }
            if ($low) {
                $this->permitsMax = $this->grown(true);
            } elseif ($this->growEnabled) {
                $this->permitsMax = self::scaleUp($this->permitsMax, $this->growNum, $this->growDen);
            }

            return;
        }
        if ($low) {
            $this->permitsMax = $this->grown(true);

            return;
        }
        if ($this->permitsMax < $this->bootstrap) {
            $this->permitsMax = min($this->bootstrap, $this->grown(false));
        }
    }

    private static function scaleUp(int $permits, int $num, int $den): int
    {
        return max($permits, min(self::SLOT_MAX, intdiv($permits * $num + $den - 1, $den)));
    }

    private static function scaleDown(int $permits, int $num, int $den): int
    {
        $raw = intdiv($permits * $num + $den - 1, $den);

        return max(1, min($permits, $raw));
    }

    private static function elapsedMs(int $now, int $since): int
    {
        return $now >= $since ? $now - $since : $now + (self::GATE_MS_MAX - $since) + 1;
    }
}
