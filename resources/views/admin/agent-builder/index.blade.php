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
    <div class="form-group builder-test-accounts" data-builder-test-accounts data-search-url="{{ route('admin.agent-builder.test-accounts') }}">
      <input type="hidden" name="tester_list_present" value="1">
      <label for="builder-tester-search">Test accounts</label>
      <p class="form-hint" id="builder-tester-hint">These accounts can use Builder when “Allow all eligible users” is unchecked.</p>
      <input class="form-input" id="builder-tester-search" type="search" placeholder="Search by name or email…" autocomplete="off" maxlength="100" aria-describedby="builder-tester-hint" aria-controls="builder-tester-results">
      <p class="form-hint builder-tester-status" id="builder-tester-status" role="status"></p>
      <div class="builder-tester-results" id="builder-tester-results"></div>
      <ul class="builder-tester-list" aria-label="Selected test accounts" data-selected-testers>
        @foreach($testers as $tester)
          <li class="builder-tester-row">
            <input type="hidden" name="tester_ids[]" value="{{ $tester->id }}">
            <span><strong>{{ $tester->name }}</strong><small>{{ $tester->email }}</small></span>
            <button type="button" class="btn-secondary" aria-label="Remove {{ $tester->name }}" data-remove-tester>Remove</button>
          </li>
        @endforeach
      </ul>
      <template data-tester-row>
        <li class="builder-tester-row">
          <input type="hidden" name="tester_ids[]">
          <span><strong></strong><small></small></span>
          <button type="button" class="btn-secondary" data-remove-tester>Remove</button>
        </li>
      </template>
      @include('admin.partials.field-error', ['field' => 'tester_ids'])
      @foreach($errors->get('tester_ids.*') as $messages)
        <p class="admin-field-error">{{ $messages[0] }}</p>
      @endforeach
    </div>
    @include('admin.partials.field-error', ['field' => 'enabled'])
    <button type="submit" class="btn-primary">Save access settings</button>
    @if(\App\Support\AgentBuilderAccess::allows(auth()->user()))
      <a href="{{ route('ai-plus.agent-builder.index') }}" style="margin-left:12px;">Open Agent Builder</a>
    @endif
  </form>
</section>
@endsection

@push('scripts')
<script defer src="{{ asset('js/admin-agent-builder.js') }}?v={{ filemtime(public_path('js/admin-agent-builder.js')) }}"></script>
@endpush
