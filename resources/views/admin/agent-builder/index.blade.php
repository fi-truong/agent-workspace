@extends('layouts.admin')

@section('page-title', 'Agent Builder')
@section('page-desc', 'Manage access to the private preview')

@section('content')
@if(session('success'))
  <div class="alert-success" role="status">{{ session('success') }}</div>
@endif
<section class="table-section" style="max-width:680px;">
  <div class="table-toolbar"><h3 style="margin:0;">Private preview</h3></div>
  <form method="POST" action="{{ route('admin.agent-builder.update') }}" style="padding:24px;">
    @csrf
    @method('PUT')
    <input type="hidden" name="enabled" value="0">
    <label style="display:flex;align-items:center;gap:8px;">
      <input type="checkbox" name="enabled" value="1" @checked((bool) old('enabled', $enabled))>
      Enable Agent Builder
    </label>
    <label for="builder-tester-email" style="display:block;margin-top:18px;">Tester account email</label>
    <input class="form-input" id="builder-tester-email" name="tester_email" type="email" value="{{ old('tester_email', $email) }}" aria-describedby="builder-tester-hint">
    <p class="text-muted" id="builder-tester-hint">Only this account can open and use Agent Builder while the preview is enabled.</p>
    @include('admin.partials.field-error', ['field' => 'tester_email'])
    @include('admin.partials.field-error', ['field' => 'enabled'])
    <button type="submit" class="btn-primary">Save preview settings</button>
    @if(\App\Support\AgentBuilderAccess::allows(auth()->user()))
      <a href="{{ route('ai-plus.agent-builder.index') }}" style="margin-left:12px;">Open Agent Builder</a>
    @endif
  </form>
</section>
@endsection
