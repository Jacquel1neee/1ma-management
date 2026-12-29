<?php

namespace App\Services;

use DomainException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

final class AcademyRetryReservationGuard
{
    public function assertNoUnresolvedLocked(
        string $direction,
        int $organizationId,
        int $submissionId
    ): void {
        if (! in_array($direction, ['incoming', 'outgoing'], true)) {
            throw new DomainException('Invalid payment direction.');
        }

        if (DB::transactionLevel() < 1) {
            throw new DomainException(
                'Reservation protection requires a transaction.'
            );
        }

        $reservations = 'academy_'.$direction.'_retry_reservations';
        $authorizations = 'academy_'.$direction.'_retry_authorizations';

        if (
            ! Schema::hasTable($reservations)
            || ! Schema::hasTable($authorizations)
        ) {
            throw new DomainException(
                'Payment reservation protection is unavailable.'
            );
        }

        $authorizationIds = DB::table($authorizations)
            ->where('organization_id', $organizationId)
            ->where('submission_id', $submissionId)
            ->lockForUpdate()
            ->pluck('id');

        $reservation = DB::table($reservations)
            ->where('organization_id', $organizationId)
            ->whereIn('authorization_id', $authorizationIds)
            ->where('status', 'reserved')
            ->lockForUpdate()
            ->first();

        if ($reservation !== null) {
            throw new DomainException(
                'An existing transfer reservation must be resolved before this operation.'
            );
        }
    }
}
