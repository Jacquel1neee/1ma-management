<?php

namespace App\Http\Controllers\Auth;

use App\Http\Controllers\Controller;
use App\Models\User;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Str;
use Illuminate\Validation\Rules\Password;
use Illuminate\Validation\ValidationException;

class ForcePasswordChangeController extends Controller
{
    public function show(Request $request)
    {
        if (! $request->user()->must_change_password) {
            return redirect()->route('dashboard');
        }

        return response()
            ->view('auth.force-password-change')
            ->header('Cache-Control', 'no-store, private');
    }

    public function update(Request $request)
    {
        if (! $request->user()->must_change_password) {
            return redirect()->route('dashboard');
        }

        $validated = $request->validate([
            'current_password' => [
                'required',
                'string',
                'max:72',
            ],
            'password' => [
                'required',
                'string',
                'max:72',
                Password::min(12)
                    ->letters()
                    ->numbers(),
                'confirmed',
                'different:current_password',
            ],
        ]);

        if (strlen($validated['password']) > 72) {
            throw ValidationException::withMessages([
                'password' => 'The password must not exceed 72 bytes.',
            ]);
        }

        $user = DB::transaction(function () use (
            $request,
            $validated
        ) {
            $user = User::query()
                ->lockForUpdate()
                ->findOrFail($request->user()->id);

            abort_unless($user->isActive(), 403);

            abort_unless($user->must_change_password, 403);

            if (
                strlen($validated['current_password']) > 72 ||
                ! Hash::check(
                    $validated['current_password'],
                    $user->password
                )
            ) {
                throw ValidationException::withMessages([
                    'current_password' => 'The current password is incorrect.',
                ]);
            }

            $user->forceFill([
                'password' => Hash::make(
                    $validated['password']
                ),
                'must_change_password' => false,
                'remember_token' => Str::random(60),
            ])->save();

            if (config('session.driver') === 'database') {

                DB::connection(config('session.connection'))
                    ->table(config('session.table', 'sessions'))
                    ->where('user_id', $user->id)
                    ->delete();
            }

            return $user;
        });

        Auth::guard('web')->logout();

        $request->session()->invalidate();

        $request->session()->regenerateToken();

        Auth::guard('web')->login($user->fresh(), false);

        $request->session()->regenerate();

        return redirect()
            ->route('dashboard')
            ->with(
                'status',
                'Password updated successfully.'
            );
    }
}
