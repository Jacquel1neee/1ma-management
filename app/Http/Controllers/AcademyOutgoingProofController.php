<?php

namespace App\Http\Controllers;

use App\Services\AcademyOutgoingProofAccessService;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

class AcademyOutgoingProofController extends Controller
{
    public function __invoke(
        Request $request,
        int $organizationId,
        int $submissionId,
        AcademyOutgoingProofAccessService $service
    ): Response {
        return $service->download(
            $request,
            $organizationId,
            $submissionId
        );
    }
}
