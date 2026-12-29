<?php

namespace App\Services;

use DomainException;
use Illuminate\Support\Facades\DB;

final class AcademyPaymentNotificationService
{
    public function record(
        string $direction,
        int $organizationId,
        int $submissionId,
        int $eventId,
        string $eventType
    ): void {
        if (DB::transactionLevel() < 1) {
            throw new DomainException(
                'Payment notification requires an active transaction.'
            );
        }

        if (! in_array($direction, ['incoming', 'outgoing'], true)) {
            throw new DomainException('Invalid payment direction.');
        }

        if ($eventId < 1 || $submissionId < 1 || $organizationId < 1) {
            throw new DomainException('Invalid payment notification context.');
        }

        $table = $direction === 'incoming'
            ? 'academy_payment_submissions'
            : 'academy_outgoing_submissions';

        $submission = DB::table($table)
            ->where('organization_id', $organizationId)
            ->where('id', $submissionId)
            ->lockForUpdate()
            ->first();

        if (! $submission) {
            throw new DomainException('Payment submission not found.');
        }

        $payerId = (int) ($direction === 'incoming'
            ? $submission->submitted_by
            : $submission->payer_user_id);

        $recipientId = (int) $submission->recipient_user_id;

        if ($payerId < 1 || $recipientId < 1 || $payerId === $recipientId) {
            throw new DomainException('Invalid payment participants.');
        }

        [$userId, $title, $message, $expectedStatus] = match ($eventType) {
            'proof_submitted' => [
                $recipientId,
                'New payment proof',
                'A payment proof is awaiting your review.',
                'pending',
            ],
            'proof_resubmitted' => [
                $recipientId,
                'Corrected payment proof',
                'A payment proof has been resubmitted for your review.',
                'pending',
            ],
            'payment_approved' => [
                $payerId,
                'Payment approved',
                'Your payment has been approved. View your payment history for details.',
                'confirmed',
            ],
            'payment_rejected' => [
                $payerId,
                'Payment rejected',
                'Review the rejection reason in your payment history before taking further action.',
                'disputed',
            ],
            default => throw new DomainException(
                'Invalid payment notification event.'
            ),
        };

        if ($submission->status !== $expectedStatus) {
            throw new DomainException(
                'Payment notification does not match submission status.'
            );
        }

        $eventTable = $direction === 'incoming'
            ? 'academy_payment_receipt_events'
            : 'academy_outgoing_receipt_events';

        $event = DB::table($eventTable)
            ->where('organization_id', $organizationId)
            ->where('submission_id', $submissionId)
            ->where('id', $eventId)
            ->first();

        $expectedActor = in_array(
            $eventType,
            ['proof_submitted', 'proof_resubmitted'],
            true
        ) ? $payerId : $recipientId;

        $expectedEvent = match ($eventType) {
            'proof_submitted' => 'proof_submitted',
            'proof_resubmitted' => 'proof_resubmitted',
            'payment_approved' => 'receipt_confirmed',
            'payment_rejected' => 'issue_reported',
        };

        if (
            ! $event
            || (int) $event->actor_id !== $expectedActor
            || $event->event_type !== $expectedEvent
            || $event->new_status !== $expectedStatus
        ) {
            throw new DomainException(
                'Payment notification requires a matching persisted receipt event.'
            );
        }

        $key = implode(':', [
            'payment',
            $direction,
            $submissionId,
            $eventId,
            $eventType,
        ]);

        $existing = DB::table('academy_notifications')
            ->where('organization_id', $organizationId)
            ->where('user_id', $userId)
            ->where('event_key', $key)
            ->exists();

        if ($existing) {
            return;
        }

        DB::table('academy_notifications')->insert([
            'organization_id' => $organizationId,
            'user_id' => $userId,
            'module' => 'payments',
            'event_type' => $eventType,
            'event_key' => $key,
            'title' => $title,
            'message' => $message,
            'read_at' => null,
            'created_at' => now(),
            'updated_at' => now(),
        ]);
    }
}
