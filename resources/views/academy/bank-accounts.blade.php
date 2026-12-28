@extends('layouts.management')
@section('title', 'Bank Account Settings | 1MA Digital')
@section('content')
<div class="academy-workspace"><main class="mx-auto max-w-4xl space-y-6 p-4 sm:p-8">
<a class="underline" href="{{ route('admin.dashboard') }}">Dashboard / 后台</a>
<h1 class="text-2xl font-bold">{{ $scope === 'academy' ? 'Academy' : 'Personal' }} Bank Accounts / 收款账户</h1>
@if(session('status'))<p role="status">{{ session('status') }}</p>@endif
@foreach($errors->all() as $error)<p role="alert">{{ $error }}</p>@endforeach
<section class="dashboard-panel panel space-y-4">
@forelse($accounts as $account)
<div class="rounded-lg border p-4 space-y-2">
<p class="font-semibold">{{ $account->bank_name }} · •••• {{ $account->account_last_four }}</p>
<p>{{ $account->account_holder }} — {{ $account->is_active ? ($account->is_default ? 'Default / 默认' : 'Active / 启用') : 'Disabled / 停用' }}</p>
@if($account->is_active)
<form method="POST" action="{{ route('bank.accounts.change',$scope) }}" class="space-y-2">@csrf
<input type="hidden" name="organization_id" value="{{ $org }}"><input type="hidden" name="account_id" value="{{ $account->id }}">
<label class="block">Current password / 当前密码 <input type="password" name="password" required autocomplete="current-password"></label>
@if(!$account->is_default)<button class="rounded-lg border px-4 py-2" name="operation" value="default">Set default / 设为默认</button>@endif
<button class="rounded-lg border px-4 py-2" name="operation" value="disable">Disable / 停用</button>
</form>
@endif
</div>
@empty<p>No receiving accounts / 暂无收款账户</p>@endforelse
</section>
<section class="dashboard-panel panel"><h2 class="text-lg font-semibold">Add account / 新增账户</h2>
<p class="muted">To replace an account, add the new account and disable the old one. / 更换账户请新增后停用旧账户。</p>
<form method="POST" action="{{ route('bank.accounts.change',$scope) }}" class="space-y-4">@csrf
<input type="hidden" name="organization_id" value="{{ $org }}"><input type="hidden" name="operation" value="create">
<label class="block">Bank name / 银行<input class="block w-full" name="bank_name" required maxlength="120"></label>
<label class="block">Account holder / 户名<input class="block w-full" name="account_holder" required maxlength="200"></label>
<label class="block">Account number / 账号<input class="block w-full" name="account_number" inputmode="numeric" pattern="[0-9]{5,34}" required maxlength="34" autocomplete="off"></label>
<label class="block">Current password / 当前密码<input class="block w-full" type="password" name="password" required autocomplete="current-password"></label>
<button class="rounded-lg border px-4 py-2">Save account / 保存</button>
</form></section></main></div>
@endsection
