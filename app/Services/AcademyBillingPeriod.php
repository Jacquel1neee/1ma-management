<?php

namespace App\Services;

use Carbon\CarbonImmutable;
use InvalidArgumentException;

class AcademyBillingPeriod
{
    public function calculate(string $mode, string $anchor, string $cursor): array
    {
        $start = CarbonImmutable::parse($cursor)->startOfDay();
        $original = CarbonImmutable::parse($anchor)->startOfDay();
        if ($start->lt($original) || ! in_array($mode, ['calendar', 'rolling'], true)) {
            throw new InvalidArgumentException('Invalid billing period');
        }
        $next = $start->startOfMonth()->addMonth();
        if ($mode === 'rolling') {
            $next = $next->day(min($original->day, $next->daysInMonth));
        }

        return ['start' => $start->toDateString(), 'end' => $next->subDay()->toDateString(), 'next' => $next->toDateString(), 'bonus' => $mode === 'calendar' && $start->eq($original) && $start->day !== 1];
    }

    public function minor(string $amount): int
    {
        if (! preg_match('/\A[0-9]{1,6}(?:\.[0-9]{1,2})?\z/', $amount)) {
            throw new InvalidArgumentException('Invalid monetary amount');
        }
        [$whole,$fraction] = array_pad(explode('.', $amount, 2), 2, '');

        return (int) $whole * 100 + (int) str_pad($fraction, 2, '0');
    }
}
