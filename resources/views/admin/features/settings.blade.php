@extends('layouts.main_layout')
@section('content')
<div class="container-fluid">
    <div class="row justify-content-center">
        <div class="col-lg-8">

            <h4 class="mt-4 mb-3">Feature Settings</h4>

            @if (session('success'))
                <div class="alert alert-success">{{ session('success') }}</div>
            @endif

            @if ($errors->any())
                <div class="alert alert-danger">
                    <ul class="mb-0">
                        @foreach ($errors->all() as $error)
                            <li>{{ $error }}</li>
                        @endforeach
                    </ul>
                </div>
            @endif

            <div class="card">
                <div class="card-header">
                    <strong>RPP</strong>
                </div>
                <div class="card-body">

                    <p class="text-muted">
                        Controls whether RPP is available anywhere in the product. While this is
                        off, coaches see RPP as "Coming Soon", no league can be switched to RPP,
                        and Scoreboard and Suggestions run without it.
                    </p>

                    <form method="POST" action="{{ route('admin.features.settings.update') }}">
                        @csrf
                        @method('PUT')

                        <input type="hidden" name="rpp_feature_enabled" value="0">
                        <div class="custom-control custom-switch mb-3">
                            <input type="checkbox" class="custom-control-input" id="rpp_feature_enabled"
                                   name="rpp_feature_enabled" value="1" {{ $rppEnabled ? 'checked' : '' }}>
                            <label class="custom-control-label" for="rpp_feature_enabled">
                                Enable RPP
                            </label>
                        </div>

                        <div class="alert alert-light border">
                            <div class="mb-1"><strong>What each league is set to right now</strong></div>
                            <div>With RPP: <strong>{{ $leaguesOptedIn }}</strong></div>
                            <div>Without RPP: <strong>{{ $leaguesOptedOut }}</strong></div>
                            <div>Never chosen: <strong>{{ $leaguesUnset }}</strong> (treated as Without RPP)</div>
                            <div class="text-muted mt-2 small">
                                Switching the feature off keeps every one of these. Nothing is
                                rewritten, so switching it back on restores what coaches chose.
                            </div>
                        </div>

                        <button type="submit" class="btn btn-primary">Save</button>
                    </form>

                </div>
            </div>

        </div>
    </div>
</div>
@endsection
