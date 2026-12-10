@extends('installation.layout')
@section('title', 'Activate MediSphere')
@section('content')
<section class="card activation-card">
    <h1>Activate your MediSphere server</h1>
    <p>In MediSphere Platform, register this server and issue its activation code. Enter the code and credentials of a Platform account allowed to manage servers. The code is already bound to this installation; KernelBridge continues to verify the license, enforce renewal, and provide signed packages, features, and entitlements.</p>
    @if(session('kernelbridge_license_status'))<p role="status">{{ session('kernelbridge_license_status') }}</p>@endif
    @if($needsLogin)
        <p>An installation administrator already exists. Sign in to reactivate this computer.</p>
        <a class="button" href="{{ route('login') }}">Administrator sign in</a>
    @else
        @if($errors->any())<p role="alert">{{ $errors->first() }}</p>@endif
        @unless($platformConfigured)
            <p role="alert">Platform activation is not configured. Ask the deployment administrator to set MEDISPHERE_PLATFORM_URL to the trusted HTTPS MediSphere Platform address.</p>
        @endunless
        <form method="post" action="{{ route('kernelbridge.license.activate-platform') }}">
            @csrf
            <label for="platform_code">MediSphere Platform activation code</label>
            <input id="platform_code" name="platform_code" required maxlength="255" autocomplete="off" spellcheck="false" />
            <label for="email">Platform account email</label>
            <input id="email" name="email" type="email" required maxlength="255" autocomplete="username" value="{{ old('email') }}" />
            <label for="password">Platform account password</label>
            <input id="password" name="password" type="password" required maxlength="255" autocomplete="current-password" />
            <label for="device_name">Computer name</label>
            <input id="device_name" name="device_name" maxlength="255" value="{{ old('device_name', 'MediSphere installation') }}" />
            <div class="actions"><button type="submit" @disabled(!$platformConfigured)>Activate and continue to setup</button></div>
        </form>
        @if($canVerifyExistingActivation)
            <form method="post" action="{{ route('kernelbridge.license.verify') }}">
                @csrf
                <p>If this server was activated before, check its existing KernelBridge activation instead of entering another Platform code.</p>
                <div class="actions"><button type="submit">Refresh existing activation</button></div>
            </form>
        @endif
        @if($platformActivationUrl)<p><a href="{{ $platformActivationUrl }}">Open MediSphere Platform</a></p>@endif
    @endif
</section>
@endsection
