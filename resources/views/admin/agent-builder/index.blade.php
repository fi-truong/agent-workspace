@extends('layouts.admin')

@section('page-title', 'Agent Builder')
@section('page-desc', 'Manage who can use Agent Builder')

@section('content')
@if(session('success'))
  <div class="alert-success" role="status">{{ session('success') }}</div>
@endif
<section class="table-section" style="max-width:680px;">
  <div class="table-toolbar"><h3 style="margin:0;">Access settings</h3></div>
  <form method="POST" action="{{ route('admin.agent-builder.update') }}" style="padding:24px;">
    @csrf
    @method('PUT')
    <input type="hidden" name="enabled" value="0">
    <label style="display:flex;align-items:center;gap:8px;">
      <input type="checkbox" name="enabled" value="1" @checked((bool) old('enabled', $enabled))>
      Enable Agent Builder
    </label>
    <input type="hidden" name="all_users" value="0">
    <label style="display:flex;align-items:center;gap:8px;margin-top:12px;">
      <input type="checkbox" name="all_users" value="1" @checked((bool) old('all_users', $allUsers))>
      Allow all eligible users
    </label>
    @include('admin.partials.field-error', ['field' => 'all_users'])
    <label for="builder-tester-email" style="display:block;margin-top:18px;">Tester account email</label>
    <input class="form-input" id="builder-tester-email" name="tester_email" type="email" value="{{ old('tester_email', $email) }}" aria-describedby="builder-tester-hint">
    <p class="text-muted" id="builder-tester-hint">Used for private testing when “Allow all eligible users” is unchecked.</p>
    @include('admin.partials.field-error', ['field' => 'tester_email'])
    @include('admin.partials.field-error', ['field' => 'enabled'])
    <button type="submit" class="btn-primary">Save access settings</button>
    @if(\App\Support\AgentBuilderAccess::allows(auth()->user()))
      <a href="{{ route('ai-plus.agent-builder.index') }}" style="margin-left:12px;">Open Agent Builder</a>
    @endif
  </form>
</section>
@endsection
