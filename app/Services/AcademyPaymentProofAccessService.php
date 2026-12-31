<?php

namespace App\Services;

use App\Models\Organization;
use App\Models\User;
use DomainException;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Symfony\Component\HttpFoundation\Response;

class AcademyPaymentProofAccessService
{
    public function __construct(
        private AcademyIncomingSettlementAuthorization $authorization,
        private AcademyPaymentProofStorage $storage,
        private AuditLogService $audit,
    ) {}

    public function download(
        Request $request,
        int $organizationId,
        int $submissionId
    ): Response {
        abort_unless(
            config('organization.authorization_enabled'),
            403
        );

        abort_unless(
            $request === app('request')
            && $request->hasSession()
            && $request->user() instanceof User
            && ! $request->session()->has('1ma.platform_context'),
            403
        );

        abort_unless(
            DB::getSchemaBuilder()->hasTable(
                'academy_payment_receipt_events'
            ),
            503
        );

        return DB::transaction(function () use (
            $request,
            $organizationId,
            $submissionId
        ): Response {
            $organization = Organization::query()
                ->whereKey($organizationId)
                ->where('is_active', true)
                ->lockForUpdate()
                ->first();

            abort_unless($organization, 404);

            $actor = User::query()
                ->whereKey($request->user()->id)
                ->where('is_active', true)
                ->lockForUpdate()
                ->first();

            abort_unless(
                $actor
                && ! $actor->isDeveloper()
                && ! $actor->must_change_password,
                403
            );

            $submission = DB::table('academy_payment_submissions')
                ->where('organization_id', $organizationId)
                ->where('id', $submissionId)
                ->lockForUpdate()
                ->first();

            abort_unless($submission, 404);

            $isPayer = (int) $submission->submitted_by
                === (int) $actor->id;

            $isRecipient = $submission->recipient_user_id !== null
                && (int) $submission->recipient_user_id
                    === (int) $actor->id;

            abort_unless($isPayer || $isRecipient, 404);

            if ($isPayer) {
                abort_if($isRecipient, 403);
                app(AcademyGradingParentPortal::class)->checkInvoice($organizationId, (int) $submission->invoice_id, $actor, true);
                $accessType = 'payer';
            } else {
                [$authorizedActor, $activeOrganizationId] =
                    $this->authorization->receiptContext($request);

                abort_unless(
                    (int) $authorizedActor->id === (int) $actor->id
                    && (int) $activeOrganizationId === $organizationId,
                    403
                );

                $accessType = 'recipient';
            }

            try {
                $this->storage->verify(
                    $organizationId,
                    $submission->proof_path,
                    $submission->proof_sha256
                );
            } catch (DomainException) {
                abort(404, 'Payment proof is unavailable.');
            }

            // Read a bounded snapshot and verify the exact bytes
            // that will be returned to the authorized user.
            $stream = Storage::disk('local')->readStream(
                $submission->proof_path
            );

            abort_unless(is_resource($stream), 404);

            try {
                $bytes = stream_get_contents(
                    $stream,
                    10 * 1024 * 1024 + 1
                );
            } finally {
                fclose($stream);
            }

            abort_unless(
                is_string($bytes)
                && strlen($bytes) > 0
                && strlen($bytes) <= 10 * 1024 * 1024
                && hash_equals(
                    $submission->proof_sha256,
                    hash('sha256', $bytes)
                ),
                404
            );

            $extension = pathinfo(
                $submission->proof_path,
                PATHINFO_EXTENSION
            );

            abort_unless(
                in_array($extension, ['jpg', 'png', 'pdf'], true),
                404
            );

            // External payers may not have an organization staff
            // session. Authorization is established above using
            // the original submission's immutable participant IDs.
            $this->audit->record(
                module: 'payment_receipts',
                action: 'proof_downloaded',
                actor: $actor,
                newValues: [
                    'submission_id' => $submissionId,
                    'invoice_id' => $submission->invoice_id,
                    'access_type' => $accessType,
                ],
                organizationId: $organizationId
            );

            return response($bytes, 200, [
                'Content-Type' => 'application/octet-stream',
                'Content-Disposition' => 'attachment; filename="payment-proof-'
                    .$submissionId.'.'.$extension.'"',
                'Content-Length' => (string) strlen($bytes),
                'Cache-Control' => 'private, no-store, max-age=0',
                'Pragma' => 'no-cache',
                'X-Content-Type-Options' => 'nosniff',
                'X-Frame-Options' => 'DENY',
                'Referrer-Policy' => 'no-referrer',
                'Content-Security-Policy' => "default-src 'none'; sandbox",
            ]);
        }, 1);
    }
}
