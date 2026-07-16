<?php

declare(strict_types=1);

namespace App\ValueObjects;

use App\Enums\Currency;
use App\Exceptions\CurrencyMismatchException;

final readonly class Money
{
    public function __construct(
        public int $amount,
        public Currency $currency,
    ) {}

    public function add(Money $money): self
    {
        $this->assertSameCurrency($money);

        return new self($this->amount + $money->amount, $this->currency);
    }

    public function subtract(Money $money): self
    {
        $this->assertSameCurrency($money);

        return new self($this->amount - $money->amount, $this->currency);
    }

    public function multiply(int $multiplier): self
    {
        return new self($this->amount * $multiplier, $this->currency);
    }

    public function equals(Money $money): bool
    {
        return $this->amount === $money->amount
            && $this->currency === $money->currency;
    }

    public function isGreaterThan(Money $money): bool
    {
        $this->assertSameCurrency($money);

        return $this->amount > $money->amount;
    }

    public function isLessThan(Money $money): bool
    {
        $this->assertSameCurrency($money);

        return $this->amount < $money->amount;
    }

    public function isZero(): bool
    {
        return $this->amount === 0;
    }

    public function isPositive(): bool
    {
        return $this->amount > 0;
    }

    public function isNegative(): bool
    {
        return $this->amount < 0;
    }

    public function compare(Money $money): int
    {
        $this->assertSameCurrency($money);

        return $this->amount <=> $money->amount;
    }

    public function format(): string
    {
        $absoluteAmount = abs($this->amount);
        $sign = $this->amount < 0 ? '-' : '';

        return sprintf(
            '%s%s %d.%02d',
            $sign,
            $this->currency->value,
            intdiv($absoluteAmount, 100),
            $absoluteAmount % 100,
        );
    }

    private function assertSameCurrency(Money $money): void
    {
        if ($this->currency !== $money->currency) {
            throw new CurrencyMismatchException(
                sprintf(
                    'Currency mismatch: expected %s, got %s.',
                    $this->currency->value,
                    $money->currency->value,
                ),
            );
        }
    }
}
