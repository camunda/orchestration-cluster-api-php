<?php

declare(strict_types=1);

namespace Camunda\Orchestration\Contract;

/**
 * One job command from send to confirmed outcome (`Command_Settle` / `Settle_Step` in the
 * Ada contract): `pending` → `sent` → `confirmed` | `rejected` | `unknown`. Final phases
 * are absorbing; `releaseSlot` is true exactly once, on entering one.
 *
 * @internal
 */
final class CommandSettle
{
    private const FINAL = ['confirmed', 'rejected', 'unknown'];

    /**
     * @param 'pending'|'sent'|'confirmed'|'rejected'|'unknown' $phase
     * @param 'rest'|'falcon' $transport
     */
    public function __construct(
        public readonly string $phase = 'pending',
        public readonly string $transport = 'rest',
        public readonly bool $attempted = false,
        public readonly int $ackTimeoutMs = 30000,
    ) {
    }

    /**
     * @param 'rest'|'falcon' $transport
     */
    public static function make(string $transport, int $ackTimeoutMs = 30000): self
    {
        return new self('pending', $transport, false, $ackTimeoutMs);
    }

    public function isFinal(): bool
    {
        return \in_array($this->phase, self::FINAL, true);
    }

    public function released(): bool
    {
        return $this->isFinal();
    }

    public function completed(): bool
    {
        return $this->phase === 'confirmed';
    }

    public function countsAsCompleted(): bool
    {
        return $this->phase === 'confirmed';
    }

    public function mayReleaseSlot(): bool
    {
        return $this->isFinal();
    }

    public function maySend(): bool
    {
        return $this->phase === 'pending';
    }

    public function mayRetry(): bool
    {
        return $this->phase === 'pending' && $this->attempted;
    }

    /**
     * @param 'send'|'ackOk'|'ackRejected'|'ackNotApplied'|'errorBeforeSend'|'errorAfterSend'|'duplicateAck'|'ackForUnknownCommand'|'fallbackToRest'|'abandon'|'tick' $event
     * @return array{array{releaseSlot: bool, countCompleted: bool, ignored: bool}, self}
     */
    public function step(string $event, int $elapsedMs = 0): array
    {
        $ignored = [['releaseSlot' => false, 'countCompleted' => false, 'ignored' => true], $this];
        if ($this->isFinal()) {
            return $ignored;
        }
        $pending = $this->phase === 'pending';
        $sent = $this->phase === 'sent';

        return match ($event) {
            'send' => $pending ? $this->moved('sent', $this->transport, $this->attempted) : $ignored,
            'ackOk' => $sent ? $this->finish('confirmed') : $ignored,
            'ackRejected' => $sent ? $this->finish('rejected') : $ignored,
            'ackNotApplied' => $sent ? $this->moved('pending', $this->transport, true) : $ignored,
            'errorBeforeSend' => $pending ? $this->moved('pending', $this->transport, true) : $ignored,
            'errorAfterSend' => $sent ? $this->finish('unknown') : $ignored,
            'fallbackToRest' => $sent ? $this->finish('unknown')
                : ($this->transport === 'falcon' ? $this->moved($this->phase, 'rest', $this->attempted) : $ignored),
            'abandon' => $pending ? $this->finish('rejected') : $ignored,
            'tick' => $sent && $elapsedMs >= $this->ackTimeoutMs ? $this->finish('unknown') : $ignored,
            default => $ignored,
        };
    }

    /**
     * @param 'pending'|'sent'|'confirmed'|'rejected'|'unknown' $phase
     * @param 'rest'|'falcon' $transport
     * @return array{array{releaseSlot: bool, countCompleted: bool, ignored: bool}, self}
     */
    private function moved(string $phase, string $transport, bool $attempted): array
    {
        return [
            ['releaseSlot' => false, 'countCompleted' => false, 'ignored' => false],
            new self($phase, $transport, $attempted, $this->ackTimeoutMs),
        ];
    }

    /**
     * @param 'confirmed'|'rejected'|'unknown' $phase
     * @return array{array{releaseSlot: bool, countCompleted: bool, ignored: bool}, self}
     */
    private function finish(string $phase): array
    {
        return [
            ['releaseSlot' => true, 'countCompleted' => $phase === 'confirmed', 'ignored' => false],
            new self($phase, $this->transport, $this->attempted, $this->ackTimeoutMs),
        ];
    }
}
