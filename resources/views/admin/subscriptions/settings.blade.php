@extends('layouts.main_layout')
@section('content')
    <div class="content-header">
        <div class="container-fluid">
            <div class="row mb-2">
                <div class="col-sm-6">
                    <h1 class="m-0 text-dark">Subscription Settings</h1>
                </div>
                <div class="col-sm-6">
                    <ol class="breadcrumb float-sm-right">
                        <li class="breadcrumb-item"><a href="{{ route('home') }}">Home</a></li>
                        <li class="breadcrumb-item"><a href="{{ route('admin.subscriptions.index') }}">Subscription Management</a></li>
                        <li class="breadcrumb-item active">Settings</li>
                    </ol>
                </div>
            </div>
        </div>
    </div>

    <section class="content">
        <div class="container-fluid">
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

            <div class="row">
                <div class="col-md-7">
                    <div class="card">
                        <div class="card-body">
                            <form method="POST" action="{{ route('admin.subscriptions.settings.update') }}" id="subscription-settings-form">
                                @csrf
                                @method('PUT')

                                <div class="form-group">
                                    <label for="subscription_grace_period_days">Subscription grace period (days)</label>
                                    <input type="number" min="0" step="1" class="form-control" style="max-width: 160px;"
                                           id="subscription_grace_period_days" name="subscription_grace_period_days"
                                           value="{{ old('subscription_grace_period_days', $gracePeriodDays) }}" required>
                                    <small class="form-text text-muted">
                                        Days of continued access after a paid subscription's verified period ends. 0 means access ends exactly at expiry.
                                    </small>
                                </div>

                                <hr>

                                <div class="form-group">
                                    <div class="custom-control custom-switch">
                                        <input type="checkbox" class="custom-control-input" id="subscription_enforcement_enabled"
                                               name="subscription_enforcement_enabled" value="1"
                                               {{ old('subscription_enforcement_enabled', $enforcementEnabled) ? 'checked' : '' }}>
                                        <label class="custom-control-label" for="subscription_enforcement_enabled">
                                            Enable subscription enforcement
                                        </label>
                                    </div>
                                    <small class="form-text text-muted">
                                        While off, every account keeps working exactly as before - no Head Coach can lose access over subscription status.
                                        While on, every Head Coach without an active paid subscription, a valid grace period, or a manual override will be blocked, and their subordinates with them.
                                    </small>
                                </div>

                                <div id="enforcement-warning" class="alert alert-warning" style="display: none;">
                                    <strong><i class="fas fa-exclamation-triangle"></i> Before enabling enforcement:</strong>
                                    there {{ $wouldBeBlockedCount === 1 ? 'is' : 'are' }}
                                    <strong>{{ $wouldBeBlockedCount }}</strong> of {{ $headCoachCount }} Head Coach account(s)
                                    that would lose access immediately. Review
                                    <a href="{{ route('admin.subscriptions.index') }}">Subscription Management</a>
                                    and grant overrides to any that should keep access before turning this on.

                                    <div class="custom-control custom-checkbox mt-2">
                                        <input type="checkbox" class="custom-control-input" id="enforcement_confirmed" name="enforcement_confirmed" value="1">
                                        <label class="custom-control-label" for="enforcement_confirmed">
                                            I understand and have reviewed the affected accounts.
                                        </label>
                                    </div>
                                </div>

                                <button type="submit" class="btn btn-primary">
                                    <i class="fas fa-save mr-1"></i> Save settings
                                </button>
                            </form>
                        </div>
                    </div>
                </div>
            </div>
        </div>
    </section>

    <script>
        (function () {
            var toggle = document.getElementById('subscription_enforcement_enabled');
            var warning = document.getElementById('enforcement-warning');
            var confirmBox = document.getElementById('enforcement_confirmed');
            var form = document.getElementById('subscription-settings-form');

            function sync() {
                warning.style.display = toggle.checked ? 'block' : 'none';
                if (!toggle.checked) confirmBox.checked = false;
            }

            toggle.addEventListener('change', sync);
            sync();

            form.addEventListener('submit', function (e) {
                if (toggle.checked && !confirmBox.checked) {
                    e.preventDefault();
                    confirmBox.closest('.alert').scrollIntoView({ behavior: 'smooth' });
                }
            });
        })();
    </script>
@endsection
