<?php

declare(strict_types=1);

namespace Camunda\Orchestration\Contract;

/**
 * A job lease (`Lease_Status` in the Ada contract). Complete, fail and throw settle a job
 * only while its lease is held.
 *
 * @internal
 */
enum Lease: string
{
    case Held = 'held';
    case Lost = 'lost';
    case Settled = 'settled';

    public function maySettle(): bool
    {
        return $this === self::Held;
    }

    /**
     * @return array{bool, self} Whether the settle is permitted, and the next lease.
     */
    public function settle(): array
    {
        return $this === self::Held ? [true, self::Settled] : [false, $this];
    }

    public function expire(): self
    {
        return $this === self::Held ? self::Lost : $this;
    }
}
