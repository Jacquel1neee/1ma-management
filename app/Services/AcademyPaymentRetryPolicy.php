<?php

namespace App\Services;

use DomainException;

class AcademyPaymentRetryPolicy
{
    public const RESOLUTIONS = [
        'transfer_failed',
        'transfer_returned',
    ];

    public function assertEligible(
        string $status,
        ?int $actualReceivedMinor,
        ?string $issueCode,
        string $resolution,
        string $reason,
        bool $finalTransferVerified,
        int $maximumMinor,
        int $outstandingMinor
    ): void {
        if (
            $status !== 'disputed'
            || $actualReceivedMinor !== 0
            || $issueCode !== 'not_received'
        ) {
            throw new DomainException(
                'Only a verified zero-receipt dispute is eligible.'
            );
        }

        if (
            ! $finalTransferVerified
            || ! in_array(
                $resolution,
                self::RESOLUTIONS,
                true
            )
        ) {
            throw new DomainException(
                'The original transfer must be verified as failed or returned.'
            );
        }

        if (
            trim($reason) === ''
            || mb_strlen(trim($reason)) > 500
        ) {
            throw new DomainException(
                'A valid verification reason is required.'
            );
        }

        if (
            $maximumMinor <= 0
            || $maximumMinor > 99999999
            || $maximumMinor > $outstandingMinor
        ) {
            throw new DomainException(
                'Invalid retry authorization amount.'
            );
        }
    }
}
