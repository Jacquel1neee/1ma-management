<?php

namespace App\Http\Controllers;

use App\Services\AcademyPaymentProofAccessService;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

class AcademyPaymentProofController extends Controller
{
    public function __invoke(
        Request $request,
        int $organizationId,
        int $submissionId,
        AcademyPaymentProofAccessService $access
    ): Response {
        return $access->download(
            $request,
            $organizationId,
            $submissionId
        );
    }
}
