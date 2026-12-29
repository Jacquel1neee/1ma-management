<?php

namespace App\Services;

use App\Models\AcademyIncomingRetryAuthorization;
use App\Models\AcademyOutgoingRetryAuthorization;
use Carbon\CarbonImmutable;
use DomainException;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\DB;
use LogicException;

class AcademyPaymentRetryLifecycle
{
    public function __construct(
        private AcademyPaymentRetryPolicy $policy
    ) {}

    private function configuration(string $direction): array
    {
        return match ($direction) {
            'incoming' => [
                'model' => AcademyIncomingRetryAuthorization::class,
                'submissions' => 'academy_payment_submissions',
                'payments' => 'academy_payments',
                'payer' => 'submitted_by',
                'parent' => 'invoice_id',
            ],
            'outgoing' => [
                'model' => AcademyOutgoingRetryAuthorization::class,
                'submissions' => 'academy_outgoing_submissions',
                'payments' => 'academy_outgoing_payments',
                'payer' => 'payer_user_id',
                'parent' => 'obligation_id',
            ],
            default => throw new DomainException(
                'Invalid payment direction.'
            ),
        };
    }

    private function requireTransaction(): void
    {
        if (DB::transactionLevel() < 1) {
            throw new LogicException(
                'Retry authorization requires an enclosing transaction.'
            );
        }
    }

    private function source(
        string $direction,
        int $organizationId,
        int $submissionId
    ): object {
        $this->requireTransaction();

        $config = $this->configuration($direction);

        $submission = DB::table($config['submissions'])
            ->where('organization_id', $organizationId)
            ->where('id', $submissionId)
            ->lockForUpdate()
            ->first();

        if (! $submission) {
            throw new DomainException(
                'Payment submission is unavailable.'
            );
        }

        return $submission;
    }

    private function assertUnresolved(
        string $direction,
        object $source
    ): void {
        $config = $this->configuration($direction);

        if (
            $source->status !== 'disputed'
            || $source->actual_received_minor === null
            || (int) $source->actual_received_minor !== 0
            || $source->issue_code !== 'not_received'
        ) {
            throw new DomainException(
                'The original transfer is not eligible for retry.'
            );
        }

        if (
            DB::table($config['submissions'])
                ->where(
                    'organization_id',
                    $source->organization_id
                )
                ->where(
                    'previous_submission_id',
                    $source->id
                )
                ->exists()
        ) {
            throw new DomainException(
                'The original submission has already been replaced.'
            );
        }

        if (
            DB::table($config['payments'])
                ->where(
                    'organization_id',
                    $source->organization_id
                )
                ->where('submission_id', $source->id)
                ->exists()
        ) {
            throw new DomainException(
                'The original transfer has already been credited.'
            );
        }
    }

    private function authorizations(
        string $direction,
        int $organizationId,
        int $submissionId
    ) {
        $model = $this->configuration($direction)['model'];

        return $model::query()
            ->where('organization_id', $organizationId)
            ->where('submission_id', $submissionId);
    }

    /**
     * Internal lifecycle primitive.
     *
     * The caller must authenticate the actor, establish the
     * organization context, lock the organization and calculate
     * the authoritative outstanding balance.
     *
     * Do not expose this method directly as an HTTP action.
     */
    public function issueLocked(
        string $direction,
        int $organizationId,
        int $submissionId,
        int $actorId,
        string $resolution,
        string $reason,
        bool $finalTransferVerified,
        int $maximumMinor,
        int $outstandingMinor,
        int $validHours = 24
    ): Model {
        $source = $this->source(
            $direction,
            $organizationId,
            $submissionId
        );

        app(AcademyRetryReservationGuard::class)
            ->assertNoUnresolvedLocked(
                $direction,
                $organizationId,
                $submissionId
            );

        $config = $this->configuration($direction);

        $payerId = (int) $source->{$config['payer']};
        $recipientId = (int) $source->recipient_user_id;

        if (
            $actorId !== $recipientId
            || $actorId === $payerId
        ) {
            throw new DomainException(
                'Only the designated recipient may authorize a retry.'
            );
        }

        $this->assertUnresolved($direction, $source);

        if ($validHours < 1 || $validHours > 72) {
            throw new DomainException(
                'Retry authorization validity must be between 1 and 72 hours.'
            );
        }

        $this->policy->assertEligible(
            $source->status,
            (int) $source->actual_received_minor,
            $source->issue_code,
            $resolution,
            $reason,
            $finalTransferVerified,
            $maximumMinor,
            $outstandingMinor
        );

        $now = CarbonImmutable::now('UTC');

        $existing = $this->authorizations(
            $direction,
            $organizationId,
            $submissionId
        )
            ->whereNull('revoked_at_utc')
            ->whereNull('consumed_at_utc')
            ->where('expires_at_utc', '>', $now)
            ->lockForUpdate()
            ->get();

        if ($existing->isNotEmpty()) {
            throw new DomainException(
                'An active retry authorization already exists.'
            );
        }

        $model = $config['model'];

        $authorization = new $model;

        $authorization->forceFill([
            'organization_id' => $organizationId,
            'submission_id' => $submissionId,
            'payer_user_id' => $payerId,
            'recipient_user_id' => $recipientId,
            'authorized_by' => $actorId,
            'resolution' => $resolution,
            'reason' => trim($reason),
            'maximum_minor' => $maximumMinor,
            'currency' => $source->currency,
            'authorized_at_utc' => $now,
            'expires_at_utc' => $now->addHours($validHours),
        ])->save();

        return $authorization;
    }

    public function revokeLocked(
        string $direction,
        int $organizationId,
        int $submissionId,
        int $authorizationId,
        int $actorId
    ): void {
        $source = $this->source(
            $direction,
            $organizationId,
            $submissionId
        );

        app(AcademyRetryReservationGuard::class)
            ->assertNoUnresolvedLocked(
                $direction,
                $organizationId,
                $submissionId
            );

        $config = $this->configuration($direction);

        if (
            $actorId !== (int) $source->recipient_user_id
            || $actorId === (int) $source->{$config['payer']}
        ) {
            throw new DomainException(
                'Retry authorization revocation is not permitted.'
            );
        }

        $authorization = $this->authorizations(
            $direction,
            $organizationId,
            $submissionId
        )
            ->whereKey($authorizationId)
            ->lockForUpdate()
            ->first();

        if (
            ! $authorization
            || $authorization->revoked_at_utc !== null
            || $authorization->consumed_at_utc !== null
        ) {
            throw new DomainException(
                'Retry authorization is already closed or unavailable.'
            );
        }

        $authorization->forceFill([
            'revoked_at_utc' => CarbonImmutable::now('UTC'),
        ])->save();
    }

    public function assertGrant(
        Model $authorization,
        int $payerId,
        int $recipientId,
        string $currency,
        int $amountMinor,
        CarbonImmutable $now
    ): void {
        if (
            $authorization->revoked_at_utc !== null
            || $authorization->consumed_at_utc !== null
            || $authorization->replacement_submission_id !== null
            || $authorization->authorized_at_utc === null
            || $authorization->expires_at_utc === null
            || $authorization->authorized_at_utc->gt($now)
            || $authorization->expires_at_utc->lte($now)
        ) {
            throw new DomainException(
                'Retry authorization is not active.'
            );
        }

        if (
            (int) $authorization->payer_user_id !== $payerId
            || (int) $authorization->recipient_user_id !== $recipientId
            || (int) $authorization->authorized_by !== $recipientId
            || $payerId === $recipientId
            || $authorization->currency !== $currency
            || ! in_array(
                $authorization->resolution,
                AcademyPaymentRetryPolicy::RESOLUTIONS,
                true
            )
        ) {
            throw new DomainException(
                'Retry authorization does not match the transfer.'
            );
        }

        if (
            $amountMinor < 1
            || $amountMinor > $authorization->maximum_minor
        ) {
            throw new DomainException(
                'Transfer exceeds the authorized retry amount.'
            );
        }
    }

    public function requireActiveLocked(
        string $direction,
        int $organizationId,
        int $submissionId,
        int $payerId,
        int $recipientId,
        string $currency,
        int $amountMinor
    ): Model {
        $source = $this->source(
            $direction,
            $organizationId,
            $submissionId
        );

        app(AcademyRetryReservationGuard::class)
            ->assertNoUnresolvedLocked(
                $direction,
                $organizationId,
                $submissionId
            );

        $this->assertUnresolved($direction, $source);

        $config = $this->configuration($direction);

        if (
            (int) $source->{$config['payer']} !== $payerId
            || (int) $source->recipient_user_id !== $recipientId
            || $source->currency !== $currency
        ) {
            throw new DomainException(
                'Retry source does not match the requested transfer.'
            );
        }

        $now = CarbonImmutable::now('UTC');

        $authorizations = $this->authorizations(
            $direction,
            $organizationId,
            $submissionId
        )
            ->whereNull('revoked_at_utc')
            ->whereNull('consumed_at_utc')
            ->where('expires_at_utc', '>', $now)
            ->lockForUpdate()
            ->get();

        if ($authorizations->count() !== 1) {
            throw new DomainException(
                'An explicit active retry authorization is required.'
            );
        }

        $authorization = $authorizations->first();

        $this->assertGrant(
            $authorization,
            $payerId,
            $recipientId,
            $currency,
            $amountMinor,
            $now
        );

        return $authorization;
    }

    public function consumeLocked(
        string $direction,
        int $organizationId,
        int $submissionId,
        int $authorizationId,
        int $replacementId
    ): void {
        $source = $this->source(
            $direction,
            $organizationId,
            $submissionId
        );

        app(AcademyRetryReservationGuard::class)
            ->assertNoUnresolvedLocked(
                $direction,
                $organizationId,
                $submissionId
            );

        $config = $this->configuration($direction);

        $authorization = $this->authorizations(
            $direction,
            $organizationId,
            $submissionId
        )
            ->whereKey($authorizationId)
            ->lockForUpdate()
            ->first();

        $replacement = DB::table($config['submissions'])
            ->where('organization_id', $organizationId)
            ->where('id', $replacementId)
            ->lockForUpdate()
            ->first();

        if (
            ! $authorization
            || ! $replacement
            || $replacementId === $submissionId
            || (int) $replacement->previous_submission_id !== $submissionId
            || (int) $replacement->{$config['parent']}
                !== (int) $source->{$config['parent']}
            || (int) $replacement->{$config['payer']}
                !== (int) $source->{$config['payer']}
            || (int) $replacement->recipient_user_id
                !== (int) $source->recipient_user_id
            || $replacement->currency !== $source->currency
            || $replacement->status !== 'pending'
            || $source->status !== 'disputed'
            || $source->actual_received_minor === null
            || (int) $source->actual_received_minor !== 0
            || $source->issue_code !== 'not_received'
        ) {
            throw new DomainException(
                'Replacement submission does not match the retry authorization.'
            );
        }

        if (
            DB::table($config['payments'])
                ->where('organization_id', $organizationId)
                ->where('submission_id', $submissionId)
                ->exists()
        ) {
            throw new DomainException(
                'Original transfer has already been credited.'
            );
        }

        $now = CarbonImmutable::now('UTC');

        $this->assertGrant(
            $authorization,
            (int) $replacement->{$config['payer']},
            (int) $replacement->recipient_user_id,
            $replacement->currency,
            (int) $replacement->amount_minor,
            $now
        );

        $authorization->forceFill([
            'consumed_at_utc' => $now,
            'replacement_submission_id' => $replacementId,
        ])->save();
    }
}
