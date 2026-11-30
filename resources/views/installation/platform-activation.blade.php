@extends('installation.layout')
@section('title', 'Activate MediSphere')
@section('content')
<section class="card">
    <h1>Activate with your MediSphere Platform account</h1>
    <p>In MediSphere Platform, issue an activation code for this server and copy its installation ID. Registered-server codes are bound to that ID. After activation, this server receives the account's signed packages, features, and entitlements; KernelBridge continues to verify the license and enforce renewal.</p>
    @if($needsLogin)
        <p>An installation administrator already exists. Sign in to reactivate this computer.</p>
        <a class="button" href="{{ route('login') }}">Administrator sign in</a>
    @else
        @if($errors->any())<p role="alert">{{ $errors->first() }}</p>@endif
        <form method="post" action="{{ route('kernelbridge.license.activate') }}">
            @csrf
            <label for="activation_code">Activation code</label>
            <input id="activation_code" name="activation_code" required maxlength="255" autocomplete="off" spellcheck="false" />
            <label for="installation_uuid">Installation ID from MediSphere Platform</label>
            <input id="installation_uuid" name="installation_uuid" maxlength="36" autocomplete="off" spellcheck="false" value="{{ old('installation_uuid') }}" />
            <p class="muted">Required for codes issued for a registered server. Leave blank only for an unbound activation code.</p>
            <label for="device_name">Computer name</label>
            <input id="device_name" name="device_name" maxlength="255" value="{{ old('device_name', 'MediSphere installation') }}" />
            <div class="actions"><button type="submit">Activate and continue to setup</button></div>
        </form>
        @if($platformActivationUrl)<p><a href="{{ $platformActivationUrl }}">Open MediSphere Platform</a></p>@endif
    @endif
</section>
@endsection
