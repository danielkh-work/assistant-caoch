@extends('layouts.main_layout')
@section('content')
    <div class="content-header">
        <div class="container-fluid">
            <div class="row mb-2">
                <div class="col-sm-6">
                    <h1 class="m-0 text-dark">{{ $headCoach->name }}</h1>
                </div>
                <div class="col-sm-6">
                    <ol class="breadcrumb float-sm-right">
                        <li class="breadcrumb-item"><a href="{{ route('home') }}">Home</a></li>
                        <li class="breadcrumb-item"><a href="{{ route('admin.subscriptions.index') }}">Subscription Management</a></li>
                        <li class="breadcrumb-item active">{{ $headCoach->name }}</li>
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
                <div class="alert alert-danger">{{ $errors->first() }}</div>
            @endif

            <div class="row">
                <div class="col-md-7">
                    <div class="card">
                        <div class="card-header"><strong>Subscription status</strong></div>
                        <div class="card-body">
                            <table class="table table-sm table-borderless mb-0">
                                <tr>
                                    <th style="width:220px;">Account status</th>
                                    <td><span class="badge {{ $headCoach->status === 'approved' ? 'badge-success' : 'badge-secondary' }}">{{ ucfirst($headCoach->status) }}</span></td>
                                </tr>
                                <tr>
                                    <th>Access currently allowed</th>
                                    <td>
                                        <span class="badge {{ $isEligible ? 'badge-success' : 'badge-danger' }}">
                                            {{ $isEligible ? 'Allowed' : 'Blocked' }}
                                        </span>
                                        <div class="text-muted small mt-1">{{ $reason }}</div>
                                    </td>
                                </tr>
                                @php $latest = $subscriptions->first(); @endphp
                                <tr>
                                    <th>Plan</th>
                                    <td>{{ $latest->plan ?? '—' }}</td>
                                </tr>
                                <tr>
                                    <th>Stripe status / payment status</th>
                                    <td>{{ $latest ? $latest->status.' / '.$latest->payment_status : '—' }}</td>
                                </tr>
                                <tr>
                                    <th>Subscription start</th>
                                    <td>{{ optional($latest?->starts_at)->format('Y-m-d H:i') ?? '—' }}</td>
                                </tr>
                                <tr>
                                    <th>Subscription expiry</th>
                                    <td>{{ optional($latest?->expires_at)->format('Y-m-d H:i') ?? '—' }}</td>
                                </tr>
                                <tr>
                                    <th>Last verified paid-through date</th>
                                    <td>{{ optional($latest?->last_paid_through_at)->format('Y-m-d H:i') ?? '—' }}</td>
                                </tr>
                            </table>
                        </div>
                    </div>

                    <div class="card mb-4">
                        <div class="card-header"><strong>Chargebacks / disputes</strong></div>
                        <div class="card-body p-0">
                            @if ($disputes->isEmpty())
                                <p class="text-muted mb-0 p-3">No disputes recorded against this account.</p>
                            @else
                                <table class="table table-sm table-striped mb-0">
                                    <thead>
                                        <tr>
                                            <th>Opened</th>
                                            <th>Payment</th>
                                            <th>Status</th>
                                            <th>Reason</th>
                                            <th>Amount</th>
                                            <th>Funds</th>
                                            <th>Closed</th>
                                        </tr>
                                    </thead>
                                    <tbody>
                                        @foreach ($disputes as $dispute)
                                            <tr>
                                                <td>{{ optional($dispute->opened_at)->format('Y-m-d H:i') ?? '—' }}</td>
                                                <td><code>{{ $dispute->external_payment_reference }}</code></td>
                                                <td>
                                                    @php
                                                        $badge = $dispute->isWon()
                                                            ? 'badge-success'
                                                            : ($dispute->isBlocking() ? 'badge-danger' : 'badge-secondary');
                                                    @endphp
                                                    <span class="badge {{ $badge }}">{{ str_replace('_', ' ', $dispute->status) }}</span>
                                                    @if ($dispute->isBlocking())
                                                        <br /><small class="text-muted">access suspended</small>
                                                    @endif
                                                </td>
                                                <td>{{ $dispute->reason ? str_replace('_', ' ', $dispute->reason) : '—' }}</td>
                                                <td>@if ($dispute->amount){{ strtoupper($dispute->currency) }} {{ number_format($dispute->amount / 100, 2) }}@else—@endif</td>
                                                <td>
                                                    @if ($dispute->funds_reinstated_at)
                                                        reinstated {{ $dispute->funds_reinstated_at->format('Y-m-d') }}
                                                    @elseif ($dispute->funds_withdrawn_at)
                                                        withdrawn {{ $dispute->funds_withdrawn_at->format('Y-m-d') }}
                                                    @else—@endif
                                                </td>
                                                <td>{{ optional($dispute->closed_at)->format('Y-m-d H:i') ?? 'open' }}</td>
                                            </tr>
                                        @endforeach
                                    </tbody>
                                </table>
                            @endif
                        </div>
                    </div>

                    <div class="card">
                        <div class="card-header"><strong>Subordinate accounts ({{ $subordinates->count() }})</strong></div>
                        <div class="card-body p-0">
                            <table class="table table-sm mb-0">
                                <thead>
                                    <tr><th>Name</th><th>Email</th><th>Role</th><th>Status</th></tr>
                                </thead>
                                <tbody>
                                    @forelse ($subordinates as $sub)
                                        <tr>
                                            <td>{{ $sub->name }}</td>
                                            <td>{{ $sub->email }}</td>
                                            <td>{{ $sub->role }}</td>
                                            <td>{{ ucfirst($sub->status) }}</td>
                                        </tr>
                                    @empty
                                        <tr><td colspan="4" class="text-muted text-center">No subordinate accounts.</td></tr>
                                    @endforelse
                                </tbody>
                            </table>
                        </div>
                        <div class="card-footer text-muted small">
                            Subordinates inherit this Head Coach's subscription eligibility and manual override - they are never billed or gated independently.
                        </div>
                    </div>
                </div>

                <div class="col-md-5">
                    <div class="card">
                        <div class="card-header"><strong>Manual subscription access override</strong></div>
                        <div class="card-body">
                            <p class="text-muted small">
                                Bypasses the subscription check only. It does not affect authentication,
                                approval, suspension, or this account's permissions.
                            </p>

                            @if ($headCoach->subscription_access_override)
                                <div class="alert alert-warning py-2">
                                    <i class="fas fa-key"></i> Override is currently <strong>enabled</strong>.
                                    @if ($headCoach->subscription_override_updated_at)
                                        <div class="small mt-1">
                                            Last changed {{ $headCoach->subscription_override_updated_at->format('Y-m-d H:i') }}
                                            @if ($headCoach->subscription_override_updated_by)
                                                by user #{{ $headCoach->subscription_override_updated_by }}
                                            @endif
                                        </div>
                                    @endif
                                </div>
                            @else
                                <div class="alert alert-secondary py-2">Override is currently off.</div>
                            @endif

                            <form method="POST" action="{{ route('admin.subscriptions.override', $headCoach->id) }}"
                                  onsubmit="return confirm('{{ $headCoach->subscription_access_override ? 'Disable' : 'Enable' }} manual subscription access for {{ $headCoach->name }}?');">
                                @csrf
                                <input type="hidden" name="enabled" value="{{ $headCoach->subscription_access_override ? '0' : '1' }}">
                                <input type="hidden" name="confirmed" value="1">
                                <button type="submit" class="btn {{ $headCoach->subscription_access_override ? 'btn-outline-danger' : 'btn-outline-warning' }} btn-block">
                                    {{ $headCoach->subscription_access_override ? 'Disable override' : 'Enable override' }}
                                </button>
                            </form>
                        </div>
                    </div>
                </div>
            </div>
        </div>
    </section>
@endsection
