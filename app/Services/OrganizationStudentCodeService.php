<?php

namespace App\Services;

use App\Models\Organization;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use LogicException;

class OrganizationStudentCodeService
{
    public function next(
        int $organizationId,
        string $joinedAt
    ): string {
        if (! config('organization.authorization_enabled', false)) {
            throw new LogicException(
                'Organization authorization is not enabled.'
            );
        }

        if (DB::transactionLevel() < 1) {
            throw new LogicException(
                'Student code generation requires a transaction.'
            );
        }

        $organization = Organization::query()
            ->whereKey($organizationId)
            ->where('is_active', true)
            ->lockForUpdate()
            ->firstOrFail();

        $codePrefix = $organization->student_code_prefix;

        if (! preg_match('/^[A-Z0-9]{1,15}$/D', $codePrefix)) {
            throw new LogicException(
                'Invalid organization student code prefix.'
            );
        }

        $period = Carbon::parse($joinedAt)->format('Ym');
        $prefix = $codePrefix.'-'.$period;

        DB::table('organization_student_sequences')
            ->insertOrIgnore([
                'organization_id' => $organizationId,
                'period' => $period,
                'last_number' => 0,
                'created_at' => now(),
                'updated_at' => now(),
            ]);

        $sequence = DB::table('organization_student_sequences')
            ->where('organization_id', $organizationId)
            ->where('period', $period)
            ->lockForUpdate()
            ->first();

        $number = (int) $sequence->last_number;

        // Preserve historical codes, including soft-deleted students.
        $existingCodes = DB::table('students')
            ->where('organization_id', $organizationId)
            ->where('student_code', 'like', $prefix.'%')
            ->pluck('student_code');

        foreach ($existingCodes as $code) {
            if (preg_match(
                '/^'.preg_quote($prefix, '/').'(\d{4})$/D',
                $code,
                $matches
            )) {
                $number = max($number, (int) $matches[1]);
            }
        }

        // Legacy counters may have advanced after the migration.
        if ($organization->slug === config('organization.default_slug')) {
            $legacyNumber = DB::table('student_code_sequences')
                ->where('period', $period)
                ->value('last_number');

            $number = max($number, (int) $legacyNumber);
        }

        $number++;

        if ($number > 9999) {
            throw ValidationException::withMessages([
                'joined_at' => 'Monthly student ID limit reached.',
            ]);
        }

        $code = $prefix.str_pad(
            (string) $number,
            4,
            '0',
            STR_PAD_LEFT
        );

        // Preserve the existing global student_code unique constraint.
        if (DB::table('students')->where('student_code', $code)->exists()) {
            throw new LogicException(
                'Student code conflicts with an existing academy.'
            );
        }

        DB::table('organization_student_sequences')
            ->where('organization_id', $organizationId)
            ->where('period', $period)
            ->update([
                'last_number' => $number,
                'updated_at' => now(),
            ]);

        return $code;
    }
}
