<?php

namespace App\Http\Controllers;

use App\Models\AcademyDeveloperGrant;
use App\Models\AcademyInvitation;
use App\Services\AcademyDelegationAuthorization;
use App\Services\AcademyDeveloperGrantService;
use App\Services\AcademyInvitationService;
use App\Services\AcademyOwnershipLifecycleService;
use App\Services\AcademyOwnershipService;
use Illuminate\Http\Request;

class AcademyOwnershipController extends Controller
{
    public function show(
        Request $request,
        AcademyDelegationAuthorization $authorization,
        AcademyOwnershipService $ownership
    ) {
        $organizationId = $authorization->organizationId(
            $request->user(),
            $request
        );

        return view('academy.ownership', [
            'organizationId' => $organizationId,
            'owners' => $ownership->owners($request->user()),
            'activeOwnerCount' => $ownership->activeOwnerCount(
                $request->user()
            ),
            'invitations' => AcademyInvitation::query()
                ->where('organization_id', $organizationId)
                ->latest('id')
                ->limit(100)
                ->get(),
            'grants' => AcademyDeveloperGrant::query()
                ->where('organization_id', $organizationId)
                ->latest('id')
                ->limit(100)
                ->get(),
        ]);
    }

    public function invite(
        Request $request,
        AcademyInvitationService $service
    ) {
        $data = $request->validate([
            'organization_id' => ['required', 'integer', 'min:1'],
            'target_user_id' => ['required', 'integer', 'min:1'],
            'role' => ['required', 'in:owner,admin,coach'],
            'password' => ['required', 'string', 'max:72'],
        ]);

        $service->invite(
            $request->user(),
            (int) $data['organization_id'],
            (int) $data['target_user_id'],
            $data['role'],
            $data['password'],
            $request
        );

        return back()->with('status', 'Invitation created.');
    }

    public function revokeInvitation(
        Request $request,
        int $invitation,
        AcademyInvitationService $service
    ) {
        $data = $request->validate([
            'organization_id' => ['required', 'integer', 'min:1'],
            'password' => ['required', 'string', 'max:72'],
        ]);

        $service->revoke(
            $request->user(),
            (int) $data['organization_id'],
            $invitation,
            $data['password'],
            $request
        );

        return back()->with('status', 'Invitation revoked.');
    }

    public function inbox(Request $request)
    {
        abort_unless(
            $request->user()->is_active
            && ! $request->user()->must_change_password
            && ! $request->session()->exists(
                config('platform.session_key')
            ),
            403
        );

        return view('academy.invitations', [
            'invitations' => AcademyInvitation::query()
                ->where('target_user_id', $request->user()->id)
                ->whereNull('accepted_at')
                ->whereNull('revoked_at')
                ->where('expires_at', '>', now())
                ->latest('id')
                ->limit(100)
                ->get(),
        ]);
    }

    public function accept(
        Request $request,
        int $invitation,
        AcademyInvitationService $service
    ) {
        $data = $request->validate([
            'password' => ['required', 'string', 'max:72'],
        ]);

        $service->accept(
            $request->user(),
            $invitation,
            $data['password'],
            $request
        );

        return redirect('/dashboard')
            ->with('status', 'Invitation accepted.');
    }

    public function relinquish(
        Request $request,
        AcademyOwnershipLifecycleService $service
    ) {
        $data = $request->validate([
            'organization_id' => ['required', 'integer', 'min:1'],
            'password' => ['required', 'string', 'max:72'],
        ]);

        $service->relinquish(
            $request->user(),
            (int) $data['organization_id'],
            $data['password'],
            $request
        );

        return redirect('/dashboard');
    }

    public function grant(
        Request $request,
        AcademyDeveloperGrantService $service
    ) {
        $data = $request->validate([
            'organization_id' => ['required', 'integer', 'min:1'],
            'developer_user_id' => ['required', 'integer', 'min:1'],
            'permissions' => ['required', 'array'],
            'permissions.*' => ['required', 'string'],
            'hours' => ['required', 'integer'],
            'reason' => ['required', 'string', 'max:500'],
            'password' => ['required', 'string', 'max:72'],
        ]);

        $service->grant(
            $request->user(),
            (int) $data['organization_id'],
            (int) $data['developer_user_id'],
            $data['permissions'],
            (int) $data['hours'],
            $data['reason'],
            $data['password'],
            $request
        );

        return back()->with(
            'status',
            'Grant recorded. Business access remains locked.'
        );
    }

    public function revokeGrant(
        Request $request,
        int $grant,
        AcademyDeveloperGrantService $service
    ) {
        $data = $request->validate([
            'organization_id' => ['required', 'integer', 'min:1'],
            'password' => ['required', 'string', 'max:72'],
        ]);

        $service->revoke(
            $request->user(),
            (int) $data['organization_id'],
            $grant,
            $data['password'],
            $request
        );

        return back()->with('status', 'Grant revoked.');
    }
}
