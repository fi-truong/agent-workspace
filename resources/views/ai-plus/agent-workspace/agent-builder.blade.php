@extends('layouts.ai-plus')

@section('title', 'Agent Builder — LSTS AI+')
@section('breadcrumb', 'Agent Builder')

@push('styles')
<link rel="stylesheet" href="{{ asset('css/agent-builder.css') }}?v={{ filemtime(public_path('css/agent-builder.css')) }}">
@endpush

@section('content')
<main class="builder" id="agent-builder" data-flow="{{ $flow }}"
      data-reply-url="{{ route('ai-plus.agent-builder.reply') }}"
      data-create-url="{{ route('ai-plus.agent-builder.create') }}">
  <header class="builder-header">
    <a href="{{ route('ai-plus.agent-workspace.agents.index') }}">← My Agents</a>
    <h1>Agent Builder</h1>
    <p>Describe the Agent you need. I’ll ask a couple of focused questions, then prepare a draft for you to review.</p>
  </header>

  <section class="builder-chat" aria-label="Builder conversation">
    <div id="builder-messages" class="builder-messages" role="log" hidden></div>
    <form id="builder-form" class="builder-form">
      <label for="builder-message">What should your Agent do?</label>
      <textarea id="builder-message" rows="3" maxlength="5000" placeholder="I want an Agent that helps me create classroom activities from a lesson plan…"></textarea>
      <div class="builder-actions">
        <label class="builder-attach" for="builder-files">Attach Knowledge files</label>
        <input type="file" id="builder-files" multiple accept="{{ collect(\App\Services\KnowledgeService::ALLOWED_EXTENSIONS)->map(fn ($extension) => '.'.$extension)->implode(',') }}">
        <button class="builder-primary" id="builder-send" type="submit">Send</button>
      </div>
      <ul id="builder-pending-files" class="builder-files" aria-label="Files to send" hidden></ul>
    </form>
    <p id="builder-status" class="builder-status" role="status" hidden></p>
  </section>

  <section class="builder-preview" id="builder-preview" aria-labelledby="builder-title" hidden>
    <p class="builder-kicker">Agent draft · Private</p>
    <h2 id="builder-title"></h2>
    <p id="builder-description"></p>
    <p id="builder-category" class="builder-muted"></p>
    <div id="builder-knowledge" hidden>
      <h3>Knowledge</h3>
      <ul id="builder-selected-files" class="builder-files"></ul>
    </div>
    <details id="builder-details">
      <summary>View Instructions</summary>
      <div id="builder-instructions" class="builder-copy"></div>
    </details>
    <button id="builder-create" class="builder-primary" type="button">Create Agent</button>
    <a id="builder-open" class="builder-primary" hidden>Open Agent chat</a>
  </section>
</main>
@endsection

@push('scripts')
<script defer src="{{ asset('js/agent-builder.js') }}?v={{ filemtime(public_path('js/agent-builder.js')) }}"></script>
@endpush
