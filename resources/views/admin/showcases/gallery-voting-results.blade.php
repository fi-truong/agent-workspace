@extends('layouts.admin')

@section('page-title', 'Gallery Voting Results')
@section('page-desc', 'AI+ Agent Showcase, 16 December 2026')

@section('topbar-actions')
<a href="{{ route('admin.showcases.index') }}" class="btn-secondary">Back to Showcase</a>
<a href="{{ route('admin.showcases.gallery-voting-results') }}" class="btn-secondary">Refresh results</a>
@endsection

@section('content')
<div class="stats-grid">
    <div class="stat-card">
        <div class="stat-value">{{ number_format($totalHearts) }}</div>
        <div class="stat-label">Total hearts</div>
    </div>
    <div class="stat-card">
        <div class="stat-value">{{ number_format($participants) }}</div>
        <div class="stat-label">Accounts with votes</div>
    </div>
</div>

@include('admin.partials.table', [
    'headers' => ['Station', 'Agent', 'Hearts'],
    'rows' => $results,
    'colWidths' => ['100px', 'auto', '100px'],
    'renderRow' => fn (array $result): array => [
        str_pad((string) $result['number'], 2, '0', STR_PAD_LEFT),
        e($result['name']),
        number_format($result['hearts']),
    ],
])
@endsection
