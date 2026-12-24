<?php

namespace App\Services;

use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use LogicException;

class StudentCodeService
{
    public function next(string $joinedAt): string
    {
        if (DB::transactionLevel() < 1) {
            throw new LogicException(
                'Student code generation requires a transaction.'
            );
        }

        $period = Carbon::parse($joinedAt)->format('Ym');
        $prefix = '1MA-'.$period;

        DB::table('student_code_sequences')->insertOrIgnore([
            'period' => $period,
            'last_number' => 0,
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        $sequence = DB::table('student_code_sequences')
            ->where('period', $period)
            ->lockForUpdate()
            ->first();

        $number = (int) $sequence->last_number;

        $existingCodes = DB::table('students')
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

        $number++;

        if ($number > 9999) {
            throw ValidationException::withMessages([
                'joined_at' => 'Monthly student ID limit reached.',
            ]);
        }

        DB::table('student_code_sequences')
            ->where('period', $period)
            ->update([
                'last_number' => $number,
                'updated_at' => now(),
            ]);

        return $prefix.str_pad(
            (string) $number,
            4,
            '0',
            STR_PAD_LEFT
        );
    }
}
