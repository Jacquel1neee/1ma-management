<?php

namespace App\Http\Controllers;

use App\Services\AcademyOutgoingAuthorization;
use App\Services\AcademyOutgoingBankAccessService;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Validator;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Exception\HttpExceptionInterface;

class AcademyOutgoingBankAccessController extends Controller
{
    public function __invoke(
        Request $request,
        AcademyOutgoingAuthorization $authorization,
        AcademyOutgoingBankAccessService $service
    ): Response {
        [$actor, $organizationId, $role] =
            $authorization->context($request);

        abort_unless($role === 'owner', 403);

        $validator = Validator::make(
            $request->only([
                'organization_id',
                'obligation_id',
                'bank_id',
                'password',
            ]),
            [
                'organization_id' => ['required', 'integer', 'min:1'],
                'obligation_id' => ['required', 'integer', 'min:1'],
                'bank_id' => ['required', 'integer', 'min:1'],
                'password' => ['required', 'string', 'max:255'],
            ]
        );

        // Never flash the password or sensitive request input.
        if ($validator->fails()) {
            abort(422, 'Invalid bank access request.');
        }

        $data = $validator->validated();

        abort_unless(
            (int) $data['organization_id'] === $organizationId,
            403
        );

        try {
            $details = $service->reveal(
                $request,
                $organizationId,
                (int) $data['obligation_id'],
                (int) $data['bank_id'],
                $data['password']
            );
        } catch (HttpExceptionInterface $exception) {
            $status = $exception->getStatusCode();

            $message = match ($status) {
                403 => 'Bank access denied.',
                404 => 'Payment obligation not found.',
                409 => 'This payment is not currently eligible for another transfer.',
                422 => 'Invalid bank access request.',
                503 => 'Payment service is temporarily unavailable.',
                default => 'Unable to access receiving bank details.',
            };

            return response($message, $status)
                ->withHeaders([
                    'Content-Type' => 'text/plain; charset=UTF-8',
                    'Cache-Control' => 'private, no-store, max-age=0',
                    'Pragma' => 'no-cache',
                    'X-Content-Type-Options' => 'nosniff',
                    'X-Frame-Options' => 'DENY',
                    'Content-Security-Policy' => "default-src 'none'; frame-ancestors 'none'",
                    'Referrer-Policy' => 'no-referrer',
                ]);
        } catch (ModelNotFoundException) {
            return response('Payment obligation not found.', 404)
                ->withHeaders([
                    'Content-Type' => 'text/plain; charset=UTF-8',
                    'Cache-Control' => 'private, no-store, max-age=0',
                    'X-Content-Type-Options' => 'nosniff',
                ]);
        }

        return response()
            ->view('academy.operations.outgoing-bank', [
                'details' => $details,
            ])
            ->withHeaders([
                'Cache-Control' => 'private, no-store, max-age=0',
                'Pragma' => 'no-cache',
                'X-Content-Type-Options' => 'nosniff',
                'X-Frame-Options' => 'DENY',
                'Content-Security-Policy' => "default-src 'none'; style-src 'unsafe-inline'; frame-ancestors 'none'; base-uri 'none'; form-action 'none'",
                'Referrer-Policy' => 'no-referrer',
                'X-Robots-Tag' => 'noindex, nofollow',
            ]);
    }
}
