<?php

namespace App\Services;

use App\Models\AcademyOutgoingSubmission;
use App\Models\Organization;
use App\Models\User;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Storage;
use Symfony\Component\HttpFoundation\Response;

class AcademyOutgoingProofAccessService
{
    private const MAX_BYTES = 10485760;

    public function __construct(
        private AcademyOutgoingAuthorization $authorization,
        private OrganizationWriteTransaction $transaction,
        private AcademyPaymentProofStorage $proofStorage,
        private AuditLogService $audit
    ) {}

    public function download(
        Request $request,
        int $organizationId,
        int $submissionId
    ): Response {
        [$actor, $currentOrganization] =
            $this->authorization->context($request);

        abort_unless(
            $currentOrganization === $organizationId,
            404
        );

        return $this->transaction->run(
            $actor,
            function (
                Organization $organization,
                User $freshActor
            ) use (
                $request,
                $organizationId,
                $submissionId
            ) {
                [$currentActor, $currentOrganization, $role] =
                    $this->authorization->context($request);

                abort_unless(
                    (int) $organization->id === $organizationId
                    && $currentOrganization === $organizationId
                    && (int) $currentActor->id === (int) $freshActor->id,
                    404
                );

                $submission = AcademyOutgoingSubmission::query()
                    ->where('organization_id', $organizationId)
                    ->whereKey($submissionId)
                    ->lockForUpdate()
                    ->firstOrFail();

                $payerId = (int) $submission->payer_user_id;
                $recipientId = (int) $submission->recipient_user_id;
                $actorId = (int) $freshActor->id;

                abort_if($payerId === $recipientId, 404);

                $isPayer = $actorId === $payerId
                    && $role === 'owner';

                $isRecipient = $actorId === $recipientId;

                abort_unless(
                    $isPayer || $isRecipient,
                    404
                );

                if ($isRecipient) {
                    $this->authorization->recipient(
                        $request,
                        $organizationId,
                        $recipientId,
                        $payerId
                    );
                }

                $path = (string) $submission->proof_path;
                $hash = (string) $submission->proof_sha256;

                abort_unless(
                    preg_match(
                        '/\Apayment-proofs\/'
                        .preg_quote((string) $organizationId, '/')
                        .'\/[a-zA-Z0-9-]+\.(jpg|png|pdf)\z/',
                        $path
                    ),
                    404
                );

                abort_unless(
                    preg_match('/\A[a-f0-9]{64}\z/', $hash),
                    404
                );

                $disk = Storage::disk('local');

                abort_unless($disk->exists($path), 404);

                abort_if(
                    $disk->size($path) > self::MAX_BYTES,
                    404
                );

                try {
                    $this->proofStorage->verify(
                        $organizationId,
                        $path,
                        $hash
                    );
                } catch (\DomainException) {
                    abort(404);
                }

                $stream = $disk->readStream($path);

                abort_unless(is_resource($stream), 404);

                try {
                    $bytes = stream_get_contents(
                        $stream,
                        self::MAX_BYTES + 1
                    );
                } finally {
                    fclose($stream);
                }

                abort_unless(
                    is_string($bytes)
                    && strlen($bytes) > 0
                    && strlen($bytes) <= self::MAX_BYTES
                    && hash_equals(
                        $hash,
                        hash('sha256', $bytes)
                    ),
                    404
                );

                $extension = pathinfo(
                    $path,
                    PATHINFO_EXTENSION
                );

                $this->audit->record(
                    module: 'outgoing_payments',
                    action: 'proof_downloaded',
                    actor: $freshActor,
                    subject: $submission,
                    newValues: [
                        'submission_id' => $submissionId,
                        'obligation_id' => (int) $submission->obligation_id,
                        'access_type' => $isPayer ? 'payer' : 'recipient',
                    ],
                    request: $request,
                    organizationId: $organizationId
                );

                return response(
                    $bytes,
                    200,
                    [
                        'Content-Type' => 'application/octet-stream',
                        'Content-Disposition' => 'attachment; filename="outgoing-proof-'
                            .$submissionId.'.'.$extension.'"',
                        'Cache-Control' => 'private, no-store, max-age=0',
                        'Pragma' => 'no-cache',
                        'X-Content-Type-Options' => 'nosniff',
                        'X-Frame-Options' => 'DENY',
                        'Content-Security-Policy' => "default-src 'none'; sandbox",
                        'Referrer-Policy' => 'no-referrer',
                        'X-Robots-Tag' => 'noindex, nofollow',
                    ]
                );
            }
        );
    }
}
