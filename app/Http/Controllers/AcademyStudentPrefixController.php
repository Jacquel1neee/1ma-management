<?php

namespace App\Http\Controllers;

use App\Services\AcademyOwnershipService;
use App\Services\AcademyStudentPrefixService;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\ValidationException;

class AcademyStudentPrefixController extends Controller
{
    public function update(
        Request $request,
        AcademyStudentPrefixService $service,
        AcademyOwnershipService $ownership
    ) {
        abort_unless(
            $ownership->canManageOwnership($request->user()),
            403
        );

        $validator = Validator::make(
            $request->all(),
            [
                'organization_id' => ['required', 'integer', 'min:1'],
                'current_prefix' => [
                    'required', 'string',
                    'regex:/\A[A-Z0-9]{1,15}\z/',
                ],
                'prefix' => [
                    'required', 'string',
                    'regex:/\A[A-Z0-9]{1,15}\z/',
                ],
                'password' => ['required', 'string', 'max:255'],
            ]
        );

        if ($validator->fails()) {
            if ($request->expectsJson()) {
                return response()->json([
                    'message' => 'Invalid student prefix request.',
                    'errors' => $validator->errors(),
                ], 422);
            }

            return redirect()
                ->to(route('academy.settings.show').'#student-id')
                ->withErrors($validator);
        }

        $data = $validator->validated();

        try {
            $service->change(
                $request,
                (int) $data['organization_id'],
                $data['current_prefix'],
                $data['prefix'],
                $data['password']
            );
        } catch (ValidationException $exception) {
            if ($request->expectsJson()) {
                throw $exception;
            }

            return redirect()
                ->to(route('academy.settings.show').'#student-id')
                ->withErrors($exception->errors());
        }

        return redirect()
            ->to(route('academy.settings.show').'#student-id')
            ->with('status', 'Student ID prefix updated successfully.');
    }
}
