@extends('layouts.management')

@section('title', 'Academy Management | 1MA Digital')

@section('content')

<div class="academy-workspace">

    @if(session('status'))
        <div class="dashboard-panel panel" role="status">
            {{ session('status') }}
        </div>
    @endif

    @if($errors->any())
        <div class="dashboard-panel panel absent" role="alert">
            @foreach($errors->all() as $error)
                <p>{{ $error }}</p>
            @endforeach
        </div>
    @endif

    @yield('academy-content')

</div>

@endsection
