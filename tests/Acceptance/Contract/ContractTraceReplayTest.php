<?php

declare(strict_types=1);

namespace Camunda\Orchestration\Tests\Acceptance\Contract;

use Camunda\Orchestration\Contract\AuthBackoff;
use Camunda\Orchestration\Contract\BackpressureState;
use Camunda\Orchestration\Contract\CommandSettle;
use Camunda\Orchestration\Contract\HandlerDecision;
use Camunda\Orchestration\Contract\HttpGate;
use Camunda\Orchestration\Contract\InitiationLimiter;
use Camunda\Orchestration\Contract\Lease;
use Camunda\Orchestration\Contract\PermitToken;
use Camunda\Orchestration\Contract\PollState;
use Camunda\Orchestration\Contract\Retry;
use Camunda\Orchestration\Contract\SlotState;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * Issue #208: replay the Camunda contract golden traces against the kernel in
 * `src/Contract`.
 *
 * The traces are vendored verbatim in `tests/Fixtures/contract/` from a pinned commit of
 * camunda/orchestration-cluster-api-ada (see `PINNED_COMMIT` there and
 * `scripts/sync-contract-traces.sh`). For each step: apply `event` to the state built from
 * `initial`, then assert `output` and the next `state` exactly. The event carries every
 * argument; nothing is inferred from an earlier step.
 */
final class ContractTraceReplayTest extends TestCase
{
    private const DIR = __DIR__ . '/../../Fixtures/contract';

    /** Every trace file upstream ships; a new one must be wired here, not silently skipped. */
    private const MACHINES = [
        'auth.json' => 'auth',
        'backpressure.json' => 'backpressure',
        'handler.json' => 'handler',
        'http_gate.json' => 'httpGate',
        'initiation.json' => 'initiation',
        'lease.json' => 'lease',
        'poll.json' => 'poll',
        'retry.json' => 'retry',
        'rpc_gate.json' => 'rpcGate',
        'settle.json' => 'settle',
        'slots.json' => 'slots',
    ];

    public function testEveryVendoredTraceFileIsReplayed(): void
    {
        $files = array_map('basename', glob(self::DIR . '/*.json') ?: []);
        sort($files);
        self::assertSame(array_keys(self::MACHINES), $files);
        $pin = trim((string) file_get_contents(self::DIR . '/PINNED_COMMIT'));
        self::assertMatchesRegularExpression('/^[0-9a-f]{40}$/', $pin);
    }

    /**
     * @return iterable<string, array{string, string, array<string, mixed>}>
     */
    public static function cases(): iterable
    {
        foreach (self::MACHINES as $file => $machine) {
            $trace = self::decode((string) file_get_contents(self::DIR . '/' . $file));
            self::assertSameStatic($machine, $trace['machine'] ?? null, $file);
            foreach (self::listOf($trace['cases'] ?? null) as $case) {
                $name = $case['name'] ?? $case['id'] ?? (string) \count([]);
                yield $file . ' :: ' . (\is_string($name) ? $name : json_encode($name)) => [$file, $machine, $case];
            }
        }
    }

    /**
     * @param array<string, mixed> $case
     */
    #[DataProvider('cases')]
    public function testReplay(string $file, string $machine, array $case): void
    {
        $initial = self::map($case['initial'] ?? []);
        $state = self::construct($machine, $initial);
        foreach (self::listOf($case['steps'] ?? null) as $i => $step) {
            $event = self::map($step['event']);
            [$output, $state] = self::apply($machine, $state, $event, $initial);
            $where = sprintf('%s step %d (%s)', $file, $i, json_encode($event));
            self::assertSame(self::normalize(self::map($step['output'])), self::normalize($output), "output at $where");
            self::assertSame(self::normalize(self::map($step['state'])), self::normalize(self::serialize($machine, $state)), "state at $where");
        }
    }

    /**
     * @param array<string, mixed> $initial
     */
    private static function construct(string $machine, array $initial): mixed
    {
        return match ($machine) {
            'slots' => SlotState::make(self::int($initial['capacity'])),
            'backpressure', 'rpcGate' => BackpressureState::make(
                self::int($initial['minLimit']),
                self::int($initial['maxLimit']),
                self::int($initial['recoveryWindow']),
                (bool) ($initial['observeOnly'] ?? false),
            ),
            'lease' => Lease::Held,
            'httpGate' => HttpGate::make((bool) ($initial['observeOnly'] ?? false)),
            'settle' => CommandSettle::make(
                $initial['transport'] === 'falcon' ? 'falcon' : 'rest',
                self::int($initial['ackTimeoutMs'] ?? 30000),
            ),
            'auth' => AuthBackoff::make(self::int($initial['baseMs']), self::int($initial['capMs']), self::int($initial['reminderMs'])),
            'poll' => PollState::make(self::int($initial['pollIntervalMs']), self::int($initial['errorBaseMs']), self::int($initial['errorCapMs'])),
            'initiation' => [
                (bool) $initial['enabled']
                    ? InitiationLimiter::make(
                        self::int($initial['cap']),
                        self::oneOf($initial['overflow'], ['failFast', 'block']),
                        self::int($initial['maxWaitMs']),
                    )
                    : new InitiationLimiter(false, self::int($initial['cap']), self::oneOf($initial['overflow'], ['failFast', 'block']), self::int($initial['maxWaitMs'])),
                HttpGate::make(),
            ],
            'retry', 'handler' => null,
            default => self::fail("unknown machine $machine"),
        };
    }

    /**
     * @param array<string, mixed> $e
     * @param array<string, mixed> $initial
     * @return array{array<string, mixed>, mixed}
     */
    private static function apply(string $machine, mixed $state, array $e, array $initial): array
    {
        $type = self::str($e['type']);
        switch ($machine) {
            case 'slots':
                \assert($state instanceof SlotState);

                return match ($type) {
                    'observe' => [['freeSlots' => $state->freeSlots(), 'isDrained' => $state->isDrained()], $state],
                    'requestedBatchSize' => [['requestedBatchSize' => $state->requestedBatchSize(self::int($e['permitted']))], $state],
                    'reserve' => (static function () use ($state, $e): array {
                        [$taken, $next] = $state->reserve(self::int($e['count']));

                        return [['taken' => $taken], $next];
                    })(),
                    'release' => (static function () use ($state, $e): array {
                        [$wake, $next] = $state->release(self::int($e['count']));

                        return [['wakePoller' => $wake], $next];
                    })(),
                    'markStopped' => [[], $state->markStopped()],
                    default => self::fail("slots event $type"),
                };
            case 'backpressure':
            case 'rpcGate':
                \assert($state instanceof BackpressureState);

                return match ($type) {
                    'observe' => [[], $state],
                    'backpressure' => [[], $state->onBackpressure()],
                    'healthy' => [[], $state->onHealthy()],
                    'admits' => [[
                        'usesBackpressureGate' => BackpressureState::usesBackpressureGate(self::str($e['rpc'])),
                        'admitted' => $state->admits(self::str($e['rpc']), self::int($e['outstanding'])),
                    ], $state],
                    default => self::fail("backpressure event $type"),
                };
            case 'lease':
                \assert($state instanceof Lease);

                return match ($type) {
                    'observe' => [['maySettle' => $state->maySettle()], $state],
                    'settle' => (static function () use ($state): array {
                        [$permitted, $next] = $state->settle();

                        return [['permitted' => $permitted], $next];
                    })(),
                    'expire' => [[], $state->expire()],
                    default => self::fail("lease event $type"),
                };
            case 'retry':
                return [self::retry($e, $initial), null];
            case 'handler':
                $d = HandlerDecision::decide(
                    self::oneOf($e['outcome'], ['returned', 'raised', 'commandError']),
                    self::oneOf($e['kind'], ['complete', 'leave', 'fail', 'throw']),
                    (bool) $e['ledgerTerminal'],
                    self::int($e['jobRetries']),
                    self::int($e['askedRetries']),
                );

                return [['command' => $d->command, 'retries' => $d->retries, 'reason' => $d->reason, 'suppressed' => $d->suppressed], null];
            case 'httpGate':
                \assert($state instanceof HttpGate);

                return match ($type) {
                    'observe' => [[
                        'unlimited' => $state->unlimited,
                        'permitsMax' => $state->permitsMaxOrZero(),
                        'inFlight' => $state->inFlight,
                        'severity' => $state->severity,
                        'consecutive' => $state->consecutive,
                    ], $state],
                    'acquire' => (static function () use ($state): array {
                        [$acquired, $token, $next] = $state->acquire();

                        return [['acquired' => $acquired, 'token' => self::token($token)], $next];
                    })(),
                    'release' => (static function () use ($state, $e): array {
                        [$token, $next] = $state->release(new PermitToken((bool) $e['counted'], self::int($e['generation'])));

                        return [['token' => self::token($token)], $next];
                    })(),
                    'backpressure' => [[], $state->onBackpressure(self::int($e['nowMs']))],
                    'healthy' => [[], $state->onHealthy(self::int($e['nowMs']))],
                    'floorBackoff' => (static function () use ($state): array {
                        [$min, $max] = $state->floorBackoff();

                        return [['atFloor' => $state->atFloor(), 'minMs' => $min, 'maxMs' => $max], $state];
                    })(),
                    default => self::fail("httpGate event $type"),
                };
            case 'auth':
                \assert($state instanceof AuthBackoff);

                return $state->step(
                    self::oneOf($type, ['rejected', 'requestOk', 'transientError', 'probe', 'tick']),
                    self::int($e['nowMs']),
                );
            case 'poll':
                \assert($state instanceof PollState);

                return match ($type) {
                    'tick' => [$state->output(self::int($e['elapsedMs'])), $state],
                    'activateOk' => (static function () use ($state, $e): array {
                        $next = $state->onActivateOk(self::int($e['nJobs']));

                        return [$next->output(), $next];
                    })(),
                    'activateError' => (static function () use ($state, $e): array {
                        $class = PollState::classifyActivateError(self::int($e['status']));
                        self::assertSame($e['class'], $class, 'classifyActivateError');
                        $next = $state->onActivateError($class);

                        return [$next->output(), $next];
                    })(),
                    'shouldRepoll' => [['shouldRepoll' => PollState::shouldRepoll(
                        new SlotState(self::int($e['capacity']), self::int($e['inFlight']), (bool) $e['stopped']),
                    )], $state],
                    default => self::fail("poll event $type"),
                };
            case 'initiation':
                \assert(\is_array($state) && $state[0] instanceof InitiationLimiter && $state[1] instanceof HttpGate);
                [$limiter, $gate] = $state;

                return match ($type) {
                    'acquire' => (static function () use ($limiter, $gate, $e): array {
                        [$admission, $next] = $limiter->acquire(self::int($e['waitedMs']));

                        return [['admission' => $admission], [$next, $gate]];
                    })(),
                    'release' => [[], [$limiter->release(), $gate]],
                    'outcome' => (static function () use ($limiter, $gate, $e): array {
                        [$route, $next] = $gate->routeOutcome(
                            self::oneOf($e['class'], ['activation', 'initiation', 'exempt']),
                            self::int($e['status']),
                            self::int($e['nowMs']),
                        );

                        return [['route' => $route], [$limiter, $next]];
                    })(),
                    'step' => (static function () use ($limiter, $gate, $e, $initial): array {
                        $d = Retry::initiationStep(
                            self::int($e['attempt']),
                            self::int($e['status']),
                            (bool) $e['requestSent'],
                            self::int($initial['maxAttempts']),
                            self::int($initial['baseMs']),
                            self::int($initial['maxDelayMs']),
                            (bool) ($e['sawUnknown'] ?? false),
                            (bool) ($e['idempotent'] ?? false),
                            (bool) ($e['retryUnknownOutcome'] ?? false),
                            (bool) ($e['retryBackpressure'] ?? false),
                        );

                        return [['action' => $d->action, 'reason' => $d->reason, 'delayMs' => $d->delayMs, 'nextAttempt' => $d->nextAttempt], [$limiter, $gate]];
                    })(),
                    default => self::fail("initiation event $type"),
                };
            case 'settle':
                \assert($state instanceof CommandSettle);
                [$out, $next] = $state->step(
                    self::oneOf($type, ['send', 'ackOk', 'ackRejected', 'ackNotApplied', 'errorBeforeSend', 'errorAfterSend', 'duplicateAck', 'ackForUnknownCommand', 'fallbackToRest', 'abandon', 'tick']),
                    self::int($e['elapsedMs'] ?? 0),
                );

                return [$out + [
                    'countsAsCompleted' => $next->countsAsCompleted(),
                    'mayReleaseSlot' => $next->mayReleaseSlot(),
                    'maySend' => $next->maySend(),
                    'mayRetry' => $next->mayRetry(),
                ], $next];
        }

        self::fail("unknown machine $machine");
    }

    /**
     * @param array<string, mixed> $e
     * @param array<string, mixed> $initial
     * @return array<string, mixed>
     */
    private static function retry(array $e, array $initial): array
    {
        $status = self::int($e['status'] ?? 0);

        return match ($e['type']) {
            'classifyStatus' => [
                'isRetryable' => Retry::isRetryableStatus($status),
                'isBackpressure' => Retry::isBackpressureStatus($status),
                'notApplied' => Retry::isNotAppliedStatus($status),
                'outcomeUnknown' => Retry::isOutcomeUnknownStatus($status),
            ],
            'classifyJobCommand' => [
                'retryable' => Retry::isJobCommandRetryable($status, (bool) $e['requestSent']),
                'outcomeUnknown' => Retry::isJobCommandOutcomeUnknown($status, (bool) $e['requestSent']),
            ],
            'retryDelay' => ['delayMs' => Retry::retryDelayMs(self::int($e['attempt']), self::int($initial['baseMs']), self::int($initial['maxDelayMs']))],
            'step' => (static function () use ($e, $initial, $status): array {
                $d = Retry::step(
                    self::oneOf($initial['class'], ['ordinary', 'jobCommand']),
                    self::int($e['attempt']),
                    $status,
                    (bool) $e['requestSent'],
                    self::int($initial['maxAttempts']),
                    self::int($initial['baseMs']),
                    self::int($initial['maxDelayMs']),
                    self::oneOf($e['command'] ?? 'complete', ['complete', 'fail', 'throw']),
                    (bool) ($e['fenced'] ?? false),
                    (bool) ($e['sawUnknown'] ?? false),
                    (bool) ($e['withinCutoff'] ?? false),
                    (bool) ($e['idempotent'] ?? true),
                    (bool) ($e['retryUnknownOutcome'] ?? false),
                );

                return ['action' => $d->action, 'reason' => $d->reason, 'delayMs' => $d->delayMs, 'nextAttempt' => $d->nextAttempt];
            })(),
            default => self::fail('retry event ' . self::str($e['type'])),
        };
    }

    /**
     * @return array<string, mixed>
     */
    private static function serialize(string $machine, mixed $state): array
    {
        return match (true) {
            $state instanceof SlotState => ['capacity' => $state->capacity, 'inFlight' => $state->inFlight, 'stopped' => $state->stopped],
            $state instanceof BackpressureState => [
                'minLimit' => $state->minLimit,
                'maxLimit' => $state->maxLimit,
                'currentLimit' => $state->currentLimit,
                'healthyStreak' => $state->healthyStreak,
                'recoveryWindow' => $state->recoveryWindow,
                'observeOnly' => $state->observeOnly,
            ],
            $state instanceof Lease => ['lease' => $state->value],
            $state instanceof HttpGate => [
                'observeOnly' => $state->observeOnly,
                'unlimited' => $state->unlimited,
                'permitsMax' => $state->permitsMax,
                'inFlight' => $state->inFlight,
                'carried' => $state->carried,
                'floor' => $state->floor,
                'bootstrap' => $state->bootstrap,
                'severity' => $state->severity,
                'consecutive' => $state->consecutive,
                'lastEventMs' => $state->lastEventMs,
                'lastRecoverMs' => $state->lastRecoverMs,
                'healthySinceMs' => $state->healthySinceMs,
                'hasHealthySince' => $state->hasHealthySince,
                'generation' => $state->generation,
                'windowBackpressure' => $state->windowBackpressure,
                'windowHealthy' => $state->windowHealthy,
                'lastOutcomeMs' => $state->lastOutcomeMs,
                'hasLastOutcome' => $state->hasLastOutcome,
            ],
            $state instanceof AuthBackoff => [
                'isRejected' => $state->isRejected,
                'streak' => $state->streak,
                'windowMs' => $state->windowMs,
                'windowStartMs' => $state->windowStartMs,
                'probeTaken' => $state->probeTaken,
                'lastLogMs' => $state->lastLogMs,
            ],
            $state instanceof PollState => [
                'pollIntervalMs' => $state->pollIntervalMs,
                'errorBaseMs' => $state->errorBaseMs,
                'errorCapMs' => $state->errorCapMs,
                'streak' => $state->streak,
                'backoffMs' => $state->backoffMs,
                'pacing' => $state->pacing,
                'waitMinMs' => $state->waitMinMs,
                'waitMaxMs' => $state->waitMaxMs,
            ],
            \is_array($state) && $state[0] instanceof InitiationLimiter && $state[1] instanceof HttpGate => [
                'enabled' => $state[0]->enabled,
                'cap' => $state[0]->cap,
                'overflow' => $state[0]->overflow,
                'maxWaitMs' => $state[0]->maxWaitMs,
                'inFlight' => $state[0]->inFlight,
                'activationGate' => [
                    'unlimited' => $state[1]->unlimited,
                    'permitsMax' => $state[1]->permitsMaxOrZero(),
                    'inFlight' => $state[1]->inFlight + $state[1]->carried,
                    'severity' => $state[1]->severity,
                    'consecutive' => $state[1]->consecutive,
                ],
            ],
            $state instanceof CommandSettle => [
                'phase' => $state->phase,
                'transport' => $state->transport,
                'attempted' => $state->attempted,
                'released' => $state->released(),
                'completed' => $state->completed(),
            ],
            default => [],
        };
    }

    /**
     * @return array{counted: bool, generation: int}
     */
    private static function token(PermitToken $token): array
    {
        return ['counted' => $token->counted, 'generation' => $token->generation];
    }

    /**
     * @return array<string, mixed>
     */
    private static function decode(string $json): array
    {
        return self::map(json_decode($json, true, 512, \JSON_THROW_ON_ERROR));
    }

    /**
     * @return array<string, mixed>
     */
    private static function map(mixed $value): array
    {
        if (!\is_array($value)) {
            self::fail('expected a JSON object, got ' . get_debug_type($value));
        }
        $out = [];
        foreach ($value as $k => $v) {
            $out[(string) $k] = $v;
        }

        return $out;
    }

    /**
     * @return list<array<string, mixed>>
     */
    private static function listOf(mixed $value): array
    {
        if (!\is_array($value) || !array_is_list($value)) {
            self::fail('expected a JSON array');
        }

        return array_map(self::map(...), $value);
    }

    /**
     * Sort object keys recursively so the comparison ignores key order only.
     *
     * @param array<string, mixed> $value
     * @return array<string, mixed>
     */
    private static function normalize(array $value): array
    {
        ksort($value);
        foreach ($value as $k => $v) {
            if (\is_array($v) && !array_is_list($v)) {
                $value[$k] = self::normalize(self::map($v));
            }
        }

        return $value;
    }

    private static function int(mixed $value): int
    {
        if (!\is_int($value)) {
            self::fail('expected an integer, got ' . get_debug_type($value));
        }

        return $value;
    }

    private static function str(mixed $value): string
    {
        if (!\is_string($value)) {
            self::fail('expected a string, got ' . get_debug_type($value));
        }

        return $value;
    }

    /**
     * @template T of string
     * @param list<T> $allowed
     * @return T
     */
    private static function oneOf(mixed $value, array $allowed): string
    {
        foreach ($allowed as $candidate) {
            if ($value === $candidate) {
                return $candidate;
            }
        }
        self::fail('unexpected value ' . json_encode($value));
    }

    private static function assertSameStatic(string $expected, mixed $actual, string $file): void
    {
        if ($expected !== $actual) {
            throw new \UnexpectedValueException("$file: machine is " . json_encode($actual) . ", expected $expected");
        }
    }
}
