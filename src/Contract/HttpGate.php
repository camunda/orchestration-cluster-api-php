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
 * unlimited. Leaving and re-entering unlimited bumps `generation`. Time is an argument;
 * waiter queues and sleeping stay in the caller.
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
        $g->lastEventMs = $nowMs;
        $g->hasHealthySince = false;
        $g->healthySinceMs = 0;
        ++$g->consecutive;
        if ($g->observeOnly) {
            if ($g->consecutive >= $g->severeThreshold) {
                $g->severity = 'severe';
            } elseif ($g->severity === 'healthy') {
                $g->severity = 'soft';
            }

            return $g;
        }
        if ($g->unlimited) {
            $g->permitsMax = $g->bootstrap;
            $g->unlimited = false;
            ++$g->generation;
        }
        if ($g->consecutive >= $g->severeThreshold) {
            $g->severity = 'severe';
            $next = self::scaleDown($g->permitsMax, $g->severeNum, $g->severeDen);
        } else {
            if ($g->severity === 'healthy') {
                $g->severity = 'soft';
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
        if ($g->observeOnly || $g->unlimited) {
            return $g;
        }
        if (self::elapsedMs($nowMs, $g->lastRecoverMs) < $g->recoveryIntervalMs) {
            return $g;
        }
        $g->lastRecoverMs = $nowMs;
        if (self::elapsedMs($nowMs, $g->lastEventMs) > $g->decayQuietMs) {
            if ($g->severity === 'severe') {
                $g->severity = 'soft';
            } elseif ($g->severity === 'soft') {
                $g->severity = 'healthy';
                $g->hasHealthySince = true;
                $g->healthySinceMs = $nowMs;
                $g->consecutive = 0;
            }
        }
        if ($g->severity !== 'healthy') {
            if ($g->permitsMax < $g->bootstrap) {
                $g->permitsMax = min($g->bootstrap, $g->permitsMax + $g->recoveryStep, self::SLOT_MAX);
            }

            return $g;
        }
        if ($g->hasHealthySince
            && $g->generation <= self::GENERATION_MAX - 2
            && ($g->unlimitedImmediate || self::elapsedMs($nowMs, $g->healthySinceMs) >= $g->unlimitedAfterMs)) {
            $g->carried += $g->inFlight;
            $g->inFlight = 0;
            ++$g->generation;
            $g->unlimited = true;

            return $g;
        }
        if ($g->growEnabled) {
            $raw = intdiv($g->permitsMax * $g->growNum + $g->growDen - 1, $g->growDen);
            $g->permitsMax = max($g->permitsMax, min(self::SLOT_MAX, $raw));
        }

        return $g;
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
