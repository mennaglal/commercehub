<?php

namespace App\Services\Payment;

use InvalidArgumentException;
use OverflowException;

class PaymentAmountConverter
{
    public function toMinorUnits(string $amount, int $decimalPlaces): int
    {
        $this->validateDecimalPlaces($decimalPlaces);

        $amount = trim($amount);

        if (! preg_match('/^\d+(?:\.\d+)?$/', $amount)) {
            throw new InvalidArgumentException('Invalid payment amount.');
        }

        [$whole, $fraction] = array_pad(
            explode('.', $amount, 2),
            2,
            ''
        );

        if (
            strlen($fraction) > $decimalPlaces
            && trim(substr($fraction, $decimalPlaces), '0') !== ''
        ) {
            throw new InvalidArgumentException(
                'Payment amount exceeds the currency decimal precision.'
            );
        }

        $fraction = substr(
            str_pad($fraction, $decimalPlaces, '0'),
            0,
            $decimalPlaces
        );

        $minorUnits = ltrim($whole . $fraction, '0');
        $minorUnits = $minorUnits === '' ? '0' : $minorUnits;

        $max = (string) PHP_INT_MAX;

        if (
            strlen($minorUnits) > strlen($max)
            || (
                strlen($minorUnits) === strlen($max)
                && strcmp($minorUnits, $max) > 0
            )
        ) {
            throw new OverflowException('Payment amount is too large.');
        }

        return (int) $minorUnits;
    }

    public function fromMinorUnits(
        int|string $amount,
        int $decimalPlaces
    ): string {
        $this->validateDecimalPlaces($decimalPlaces);

        $amount = (string) $amount;

        if (! preg_match('/^\d+$/', $amount)) {
            throw new InvalidArgumentException(
                'Invalid minor currency amount.'
            );
        }

        $amount = ltrim($amount, '0');
        $amount = $amount === '' ? '0' : $amount;

        if ($decimalPlaces === 0) {
            return $amount;
        }

        $amount = str_pad(
            $amount,
            $decimalPlaces + 1,
            '0',
            STR_PAD_LEFT
        );

        $whole = substr($amount, 0, -$decimalPlaces);
        $fraction = substr($amount, -$decimalPlaces);

        return $whole . '.' . $fraction;
    }

    private function validateDecimalPlaces(int $decimalPlaces): void
    {
        if ($decimalPlaces < 0 || $decimalPlaces > 3) {
            throw new InvalidArgumentException(
                'Unsupported currency decimal precision.'
            );
        }
    }
}
