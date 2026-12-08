<?php

declare(strict_types=1);

namespace Camunda\Orchestration\Contract;

/**
 * A permit returned by {@see HttpGate::acquire()}: whether it still counts, and the gate
 * generation it was taken in.
 *
 * @internal
 */
final class PermitToken
{
    public function __construct(
        public readonly bool $counted = false,
        public readonly int $generation = 0,
    ) {
    }
}
