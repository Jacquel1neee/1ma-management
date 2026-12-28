<?php

namespace App\Http\Controllers;

use App\Models\ReceivingBankAccount;
use App\Services\AcademyCoachingAuthorization;
use App\Services\AuditLogService;
use App\Services\OrganizationWriteTransaction;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Schema;

class ReceivingBankAccountController extends Controller
{
    private function context(Request $request, string $scope): array
    {
        [$actor, $org, $role] = app(AcademyCoachingAuthorization::class)->context($request);
        abort_unless(in_array($scope, ['personal', 'academy'], true), 404);
        abort_if($scope === 'academy' && $role !== 'owner', 403);
        abort_unless(Schema::hasColumn('receiving_bank_accounts', 'is_default'), 503);

        return [$actor, $org, $scope === 'academy' ? null : $actor->id];
    }

    private function accounts(int $org, ?int $recipient)
    {
        return ReceivingBankAccount::query()->where('organization_id', $org)->where('recipient_user_id', $recipient);
    }

    public function show(Request $request, string $scope)
    {
        [$actor, $org, $recipient] = $this->context($request, $scope);

        return response()->view('academy.bank-accounts', ['scope' => $scope, 'org' => $org, 'accounts' => $this->accounts($org, $recipient)->orderByDesc('is_active')->orderByDesc('is_default')->orderBy('id')->get()])->header('Cache-Control', 'no-store, private');
    }

    public function change(Request $request, string $scope)
    {
        [$actor,$org,$recipient] = $this->context($request, $scope);
        // Never flash bank details or passwords into the session on validation errors.
        $validator = validator($request->all(), [
            'organization_id' => 'required|integer', 'operation' => 'required|in:create,default,disable',
            'account_id' => 'required_unless:operation,create|nullable|integer',
            'bank_name' => 'required_if:operation,create|nullable|string|max:120',
            'account_holder' => 'required_if:operation,create|nullable|string|max:200',
            'account_number' => 'required_if:operation,create|nullable|regex:/\A[0-9]{5,34}\z/',
            'password' => 'required|string|max:1024',
        ]);
        if ($validator->fails()) {
            return redirect()->route('bank.accounts.show', $scope)->withErrors($validator);
        }
        $data = $validator->validated();
        abort_unless((int) $data['organization_id'] === $org, 403);
        app(OrganizationWriteTransaction::class)->run($actor, function ($organization, $fresh) use ($request, $scope, $org, $recipient, $data) {
            [, $currentOrg,$currentRecipient] = $this->context($request, $scope);
            abort_unless((int) $organization->id === $org && $currentOrg === $org && $currentRecipient === $recipient, 403);
            abort_unless(Hash::check($data['password'], $fresh->password), 403);
            $query = $this->accounts($org, $recipient);
            $operation = $data['operation'];
            if ($operation === 'create') {
                $account = new ReceivingBankAccount;
                $account->forceFill(['organization_id' => $org, 'recipient_user_id' => $recipient, 'bank_name' => $data['bank_name'], 'account_holder' => $data['account_holder'], 'account_number' => $data['account_number'], 'account_last_four' => substr($data['account_number'], -4), 'created_by' => $fresh->id, 'is_active' => true, 'is_default' => ! (clone $query)->where('is_active', true)->exists()])->saveOrFail();
            } else {
                $account = (clone $query)->where('is_active', true)->findOrFail($data['account_id']);
                if ($operation === 'default') {
                    (clone $query)->update(['is_default' => false]);
                    $account->forceFill(['is_default' => true])->saveOrFail();
                } else {
                    $wasDefault = (bool) $account->is_default;
                    $account->forceFill(['is_active' => false, 'is_default' => false])->saveOrFail();
                    if ($wasDefault) {
                        $next = (clone $query)->where('is_active', true)->orderBy('id')->first();
                        if ($next) {
                            $next->forceFill(['is_default' => true])->saveOrFail();
                            app(AuditLogService::class)->record('bank_accounts', 'default', $fresh, $next, [], ['scope' => $scope], $request, $org);
                        }
                    }
                }
            }
            app(AuditLogService::class)->record('bank_accounts', $operation, $fresh, $account, [], ['scope' => $scope], $request, $org);
        });

        return redirect()->route('bank.accounts.show',$scope)->with('status','Bank account settings saved.');
    }
}
