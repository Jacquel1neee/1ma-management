<?php

namespace App\Casts;

use Carbon\CarbonImmutable;
use DateTimeInterface;
use Illuminate\Contracts\Database\Eloquent\CastsAttributes;
use Illuminate\Database\Eloquent\Model;
use InvalidArgumentException;

class UtcImmutableDateTime implements CastsAttributes
{
    public function get(
        Model $model,
        string $key,
        mixed $value,
        array $attributes
    ): ?CarbonImmutable {
        if ($value === null) {
            return null;
        }

        return $this->normalize($value);
    }

    public function set(
        Model $model,
        string $key,
        mixed $value,
        array $attributes
    ): ?string {
        if ($value === null) {
            return null;
        }

        return $this->normalize($value)
            ->format('Y-m-d H:i:s');
    }

    private function normalize(mixed $value): CarbonImmutable
    {
        if ($value instanceof DateTimeInterface) {
            return CarbonImmutable::instance($value)
                ->setTimezone('UTC');
        }

        if (! is_string($value) || trim($value) === '') {
            throw new InvalidArgumentException(
                'Invalid UTC timestamp.'
            );
        }

        return CarbonImmutable::parse($value, 'UTC')
            ->setTimezone('UTC');
    }
}
