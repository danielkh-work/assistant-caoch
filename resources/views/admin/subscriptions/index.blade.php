@extends('layouts.main_layout')
@section('content')
    <div class="content-header">
        <div class="container-fluid">
            <div class="row mb-2">
                <div class="col-sm-6">
                    <h1 class="m-0 text-dark">Subscription Management</h1>
                </div>
                <div class="col-sm-6">
                    <ol class="breadcrumb float-sm-right">
                        <li class="breadcrumb-item"><a href="{{ route('home') }}">Home</a></li>
                        <li class="breadcrumb-item active">Subscription Management</li>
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

            <div class="row mb-3">
                <div class="col-12 d-flex justify-content-between align-items-center">
                    <p class="text-muted mb-0">Every Head Coach account - subscription status drives their whole team's access.</p>
                    <a href="{{ route('admin.subscriptions.settings.edit') }}" class="btn btn-outline-secondary btn-sm">
                        <i class="fas fa-cog mr-1"></i> Global subscription settings
                    </a>
                </div>
            </div>

            <div class="row">
                <div class="col-md-12">
                    <div class="card">
                        <div class="table-responsive">
                            <table class="table table-bordered mb-0">
                                <thead>
                                    <tr>
                                        <th>Head Coach</th>
                                        <th>Email</th>
                                        <th>Account status</th>
                                        <th>Subscription</th>
                                        <th>Access</th>
                                        <th>Manual override</th>
                                        <th>Subordinates</th>
                                        <th width="90px">Action</th>
                                    </tr>
                                </thead>
                                <tbody>
                                    @forelse ($headCoaches as $row)
                                        <tr>
                                            <td>{{ $row->user->name }}</td>
                                            <td>{{ $row->user->email }}</td>
                                            <td>
                                                <span class="badge {{ $row->user->status === 'approved' ? 'badge-success' : 'badge-secondary' }}">
                                                    {{ ucfirst($row->user->status) }}
                                                </span>
                                            </td>
                                            <td>
                                                @if ($row->subscription)
                                                    {{ $row->subscription->plan }}
                                                    <span class="badge badge-light">{{ $row->subscription->status }}/{{ $row->subscription->payment_status }}</span>
                                                @else
                                                    <span class="text-muted">None</span>
                                                @endif
                                            </td>
                                            <td>
                                                <span class="badge {{ $row->is_eligible ? 'badge-success' : 'badge-danger' }}">
                                                    {{ $row->is_eligible ? 'Allowed' : 'Blocked' }}
                                                </span>
                                            </td>
                                            <td>
                                                @if ($row->user->subscription_access_override)
                                                    <span class="badge badge-warning"><i class="fas fa-key"></i> Enabled</span>
                                                @else
                                                    <span class="text-muted small">Off</span>
                                                @endif
                                            </td>
                                            <td>{{ $row->subordinate_count }}</td>
                                            <td>
                                                <a href="{{ route('admin.subscriptions.show', $row->user->id) }}" class="btn btn-outline-primary btn-sm">
                                                    Manage
                                                </a>
                                            </td>
                                        </tr>
                                    @empty
                                        <tr><td colspan="8" class="text-center text-muted">No Head Coach accounts yet.</td></tr>
                                    @endforelse
                                </tbody>
                            </table>
                        </div>
                    </div>
                </div>
            </div>
        </div>
    </section>
@endsection
