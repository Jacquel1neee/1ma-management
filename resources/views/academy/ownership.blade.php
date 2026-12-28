@extends('layouts.management')

@section('title', 'Academy Ownership | 1MA Digital')

@section('content')
<div class="academy-workspace">
<div class="mx-auto max-w-5xl space-y-6 p-4">

    <div>
        <h1 class="text-2xl font-semibold">
            Academy Ownership / 道馆所有权
        </h1>
        <p class="mt-2 text-sm">
            Active Owners: {{ $activeOwnerCount }}
        </p>
    </div>

    @if(session('status'))
        <div class="rounded-xl border p-4" role="status">
            {{ session('status') }}
        </div>
    @endif

    @if($errors->any())
        <div class="rounded-xl border p-4" role="alert">
            @foreach($errors->all() as $error)
                <p>{{ $error }}</p>
            @endforeach
        </div>
    @endif

    <section class="space-y-3 rounded-xl border p-4">
        <h2 class="text-lg font-semibold">Owners / 所有者</h2>

        @foreach($owners as $owner)
            <div class="rounded-lg border p-3">
                <strong>{{ $owner['name'] }}</strong>
                <p class="text-sm">
                    Account ID: {{ $owner['user_id'] }}
                </p>
                <p class="text-sm">
                    {{ $owner['membership_active']
                        && $owner['account_active']
                        ? 'Active' : 'Inactive' }}
                </p>
            </div>
        @endforeach
    </section>

    <section class="space-y-3 rounded-xl border p-4">
        <h2 class="text-lg font-semibold">
            Invite Owner or Staff / 邀请成员
        </h2>

        <p class="text-sm">
            Use the verified existing account ID.
            Invitations expire after seven days.
        </p>

        <form method="POST"
              action="{{ route('academy.ownership.invite') }}"
              class="grid gap-3">
            @csrf

            <input type="hidden" name="organization_id"
                   value="{{ $organizationId }}">

            <label>
                Target Account ID
                <input type="number" name="target_user_id"
                       min="1"
                       class="block w-full rounded-lg border p-2">

                <label for="academy-invitation-email">
                    Registered account email
                </label>

                <input
                    type="email"
                    name="target_email"
                    id="academy-invitation-email"
                    maxlength="255"
                    autocomplete="off"
                    placeholder="name@example.com">

                <small>
                    Enter either the registered account email
                    or the user ID, not both.
                </small>

            </label>

            <label>
                Role
                <select name="role" required
                        class="block w-full rounded-lg border p-2">
                    <option value="coach">Coach</option>
                    <option value="admin">Admin</option>
                    <option value="owner">Owner</option>
                </select>
            </label>

            <label>
                Confirm your password
                <input type="password" name="password"
                       autocomplete="current-password" required
                       class="block w-full rounded-lg border p-2">
            </label>

            <button class="rounded-lg border p-3 font-semibold">
                Create Invitation
            </button>
        </form>
    </section>

    <section class="space-y-3 rounded-xl border p-4">
        <h2 class="text-lg font-semibold">Invitations</h2>

        @forelse($invitations as $invitation)
            <div class="space-y-2 rounded-lg border p-3">
                <p>
                    #{{ $invitation->id }}
                    · Account {{ $invitation->target_user_id }}
                    · {{ ucfirst($invitation->role) }}
                </p>

                <p class="text-sm">
                    {{ $invitation->accepted_at ? 'Accepted'
                        : ($invitation->revoked_at ? 'Revoked'
                        : ($invitation->isPending()
                        ? 'Pending' : 'Expired')) }}
                </p>

                <p class="text-sm">
                    Expires: {{ $invitation->expires_at }}
                </p>

                @if($invitation->isPending())
                    <form method="POST"
                          action="{{ route('academy.invitations.revoke', $invitation->id) }}"
                          class="grid gap-2">
                        @csrf
                        <input type="hidden" name="organization_id"
                               value="{{ $organizationId }}">

                        <input type="password" name="password"
                               autocomplete="current-password"
                               placeholder="Confirm password"
                               aria-label="Confirm password"
                               required
                               class="rounded-lg border p-2">

                        <button class="rounded-lg border p-2">
                            Revoke Invitation
                        </button>
                    </form>
                @endif
            </div>
        @empty
            <p>No invitations.</p>
        @endforelse
    </section>

    <section class="space-y-3 rounded-xl border p-4">
        <h2 class="text-lg font-semibold">
            Developer Business Authorization
        </h2>

        <p class="text-sm">
            Authorization records only. Business access remains
            locked until security cutover is completed.
        </p>

        <form method="POST"
              action="{{ route('academy.developer-grants.create') }}"
              class="grid gap-3">
            @csrf

            <input type="hidden" name="organization_id"
                   value="{{ $organizationId }}">

            <label>
                Developer Account ID
                <input type="number" name="developer_user_id"
                       min="1" required
                       class="block w-full rounded-lg border p-2">
            </label>

            <fieldset class="space-y-2">
                <legend class="font-semibold">
                    Authorized Scopes
                </legend>

                @foreach(config('developer-business.scopes') as $scope)
                    <label class="flex items-center gap-2">
                        <input type="checkbox"
                               name="permissions[]"
                               value="{{ $scope }}">
                        <span>{{ $scope }}</span>
                    </label>
                @endforeach
            </fieldset>

            <label>
                Validity (hours)
                <input type="number" name="hours"
                       min="1"
                       max="{{ config('developer-business.maximum_hours') }}"
                       value="24" required
                       class="block w-full rounded-lg border p-2">
            </label>

            <label>
                Reason
                <textarea name="reason" maxlength="500"
                          required
                          class="block w-full rounded-lg border p-2"></textarea>
            </label>

            <label>
                Confirm your password
                <input type="password" name="password"
                       autocomplete="current-password" required
                       class="block w-full rounded-lg border p-2">
            </label>

            <button class="rounded-lg border p-3 font-semibold">
                Record Authorization
            </button>
        </form>

        @foreach($grants as $grant)
            <div class="space-y-2 rounded-lg border p-3">
                <p>
                    Developer #{{ $grant->developer_user_id }}
                    · {{ $grant->isEffective()
                        ? 'Recorded / Valid' : 'Inactive' }}
                </p>

                <p class="text-sm">
                    {{ implode(', ', $grant->permissions ?? []) }}
                </p>

                <p class="text-sm">
                    Expires: {{ $grant->expires_at }}
                </p>

                @if($grant->isEffective())
                    <form method="POST"
                          action="{{ route('academy.developer-grants.revoke', $grant->id) }}"
                          class="grid gap-2">
                        @csrf

                        <input type="hidden" name="organization_id"
                               value="{{ $organizationId }}">

                        <input type="password" name="password"
                               autocomplete="current-password"
                               placeholder="Confirm password"
                               aria-label="Confirm password"
                               required
                               class="rounded-lg border p-2">

                        <button class="rounded-lg border p-2">
                            Revoke Authorization
                        </button>
                    </form>
                @endif
            </div>
        @endforeach
    </section>

    <section class="space-y-3 rounded-xl border p-4">
        <h2 class="text-lg font-semibold">
            Relinquish Ownership / 退出所有权
        </h2>

        @if($activeOwnerCount > 1)
            <form method="POST"
                  action="{{ route('academy.ownership.relinquish') }}"
                  class="grid gap-3">
                @csrf

                <input type="hidden" name="organization_id"
                       value="{{ $organizationId }}">

                <label class="flex items-center gap-2">
                    <input type="checkbox" required>
                    I understand that I will lose my Owner role.
                </label>

                <input type="password" name="password"
                       autocomplete="current-password"
                       aria-label="Confirm password"
                       required
                       class="rounded-lg border p-2">

                <button class="rounded-lg border p-3 text-red-600">
                    Relinquish Ownership
                </button>
            </form>
        @else
            <p>The last active Owner cannot relinquish ownership.</p>
        @endif
    </section>
</div>
</div>
@endsection
