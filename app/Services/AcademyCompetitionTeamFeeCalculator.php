<?php

namespace App\Services;

use Illuminate\Validation\ValidationException;

class AcademyCompetitionTeamFeeCalculator
{
    private function invalid(string $message): never
    {
        throw ValidationException::withMessages([
            'team_fee' => $message,
        ]);
    }

    public function calculate(
        string $mode,
        int $feeMinor,
        array $studentIds,
        ?int $singlePayerStudentId = null
    ): array {
        if (! in_array($mode, [
            'free',
            'per_player',
            'team_split',
            'team_single',
        ], true)) {
            $this->invalid('Unknown team fee mode.');
        }

        if (
            ! array_is_list($studentIds)
            || count($studentIds) < 2
            || count($studentIds) > 65535
        ) {
            $this->invalid('Invalid team roster.');
        }

        foreach ($studentIds as $id) {
            if (! is_int($id) || $id < 1) {
                $this->invalid('Invalid student identifier.');
            }
        }

        if (count(array_unique($studentIds)) !== count($studentIds)) {
            $this->invalid('Duplicate student.');
        }

        if ($feeMinor < 0 || $feeMinor > 99999999) {
            $this->invalid('Invalid team fee.');
        }

        sort($studentIds, SORT_NUMERIC);

        if ($mode !== 'team_single' && $singlePayerStudentId !== null) {
            $this->invalid('Unexpected single payer.');
        }

        if ($mode === 'free') {
            if ($feeMinor !== 0) {
                $this->invalid('Free divisions must have a zero fee.');
            }

            return [];
        }

        if ($feeMinor === 0) {
            $this->invalid('Paid divisions require a positive fee.');
        }

        if ($mode === 'team_single') {
            if (! in_array($singlePayerStudentId, $studentIds, true)) {
                $this->invalid('The selected student must belong to this team.');
            }

            return [$singlePayerStudentId => $feeMinor];
        }

        if ($mode === 'per_player') {
            return array_fill_keys($studentIds, $feeMinor);
        }

        $count = count($studentIds);

        if ($feeMinor < $count) {
            $this->invalid('The fee is too small to split into positive shares.');
        }

        $base = intdiv($feeMinor, $count);
        $remainder = $feeMinor % $count;
        $charges = [];

        foreach ($studentIds as $index => $id) {
            $charges[$id] = $base + ($index < $remainder ? 1 : 0);
        }

        if (array_sum($charges) !== $feeMinor) {
            $this->invalid('Fee allocation mismatch.');
        }

        return $charges;
    }
}
