<?php

namespace App\Services;

use App\Models\AcademyCompetition;
use App\Models\AcademyCompetitionDivision;
use App\Models\Student;
use Carbon\CarbonImmutable;

class AcademyCompetitionEligibility
{
    public function reasons(
        AcademyCompetition $competition,
        AcademyCompetitionDivision $division,
        Student $student,
        ?int $weightGrams = null
    ): array {
        if (
            ! $competition->exists
            || ! $division->exists
            || ! $student->exists
            || (int) $competition->organization_id
                !== (int) $division->organization_id
            || (int) $competition->organization_id
                !== (int) $student->organization_id
            || (int) $competition->id !== (int) $division->competition_id
        ) {
            return ['invalid_scope'];
        }

        $reasons = [];

        if ($student->trashed() || $student->status !== 'active') {
            $reasons[] = 'inactive_student';
        }

        if (! $competition->isPublished()) {
            $reasons[] = 'registration_not_open';
        }

        if (
            CarbonImmutable::parse(
                $competition->registration_closes_at_utc,
                'UTC'
            )->lessThanOrEqualTo(now('UTC'))
        ) {
            $reasons[] = 'registration_expired';
        }

        if (
            $division->minimum_age !== null
            || $division->maximum_age !== null
        ) {
            if (! $student->date_of_birth) {
                $reasons[] = 'birth_date_required';
            } else {
                $date = CarbonImmutable::parse(
                    $competition->starts_at_utc,
                    'UTC'
                )->setTimezone($competition->timezone)->startOfDay();

                $birth = CarbonImmutable::parse(
                    $student->date_of_birth->format('Y-m-d'),
                    $competition->timezone
                )->startOfDay();

                if ($birth->greaterThan($date)) {
                    $reasons[] = 'invalid_birth_date';
                } else {
                    $age = $birth->diff($date)->y;

                    if (
                        $division->minimum_age !== null
                        && $age < $division->minimum_age
                    ) {
                        $reasons[] = 'below_minimum_age';
                    }

                    if (
                        $division->maximum_age !== null
                        && $age > $division->maximum_age
                    ) {
                        $reasons[] = 'above_maximum_age';
                    }
                }
            }
        }

        if (
            $division->gender !== null
            && $student->gender !== $division->gender
        ) {
            $reasons[] = 'gender_mismatch';
        }

        if (
            $division->minimum_belt !== null
            || $division->maximum_belt !== null
        ) {
            $belts = array_keys(config('academy.belts', []));

            $rank = array_search($student->belt_rank, $belts, true);

            $min = $division->minimum_belt === null
                ? 0
                : array_search($division->minimum_belt, $belts, true);

            $max = $division->maximum_belt === null
                ? count($belts) - 1
                : array_search($division->maximum_belt, $belts, true);

            if (
                $rank === false
                || $min === false
                || $max === false
                || $rank < $min
                || $rank > $max
            ) {
                $reasons[] = 'belt_mismatch';
            }
        }

        if (
            $division->minimum_weight_g !== null
            || $division->maximum_weight_g !== null
        ) {
            if ($weightGrams === null || $weightGrams <= 0) {
                $reasons[] = 'weight_required';
            } else {
                if (
                    $division->minimum_weight_g !== null
                    && $weightGrams < $division->minimum_weight_g
                ) {
                    $reasons[] = 'below_minimum_weight';
                }

                if (
                    $division->maximum_weight_g !== null
                    && $weightGrams > $division->maximum_weight_g
                ) {
                    $reasons[] = 'above_maximum_weight';
                }
            }
        }

        return $reasons;
    }
}
