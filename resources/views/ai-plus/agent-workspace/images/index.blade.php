@extends('layouts.ai-plus')

@section('title', 'Image Studio — LSTS AI+')
@section('screen-class', 'lsts-ai-image')

@section('breadcrumb', 'Agent Workspace')

@section('content')
<script>
window.__IMAGE_INITIAL_RESULTS__ = @json($initialImages);
window.__IMAGE_CONVERSATION_ID__ = @json($activeConversationId);
</script>
<div class="image-workspace">
  <aside class="image-sidebar">
    <div class="image-sidebar-header"><h2>Agent Workspace</h2></div>
    <nav class="workspace-tabs" aria-label="Workspace sections">
      <a href="{{ route('ai-plus.agent-workspace.index') }}" class="ws-tab"><span class="icon">@include('partials.lsts-ai-icon', ['name' => 'chat'])</span><span>Chat</span></a>
      <a href="{{ route('ai-plus.agent-workspace.agents.index') }}" class="ws-tab"><span class="icon">@include('partials.lsts-ai-icon', ['name' => 'agents'])</span><span>Agents</span></a>
      <a href="{{ route('ai-plus.agent-workspace.images.index') }}" class="ws-tab active"><span class="icon">@include('partials.lsts-ai-icon', ['name' => 'image'])</span><span>Image</span></a>
    </nav>
    <div class="image-history">
      <div class="image-history-heading"><span>Image history</span><a href="{{ route('ai-plus.agent-workspace.images.index') }}" title="New image session">+</a></div>
      @forelse($imageConversations as $conversation)
      <div class="image-history-wrap"><a href="{{ route('ai-plus.agent-workspace.images.index', ['conversation_id' => $conversation->id]) }}" class="image-history-item {{ $activeConversationId === $conversation->id ? 'active' : '' }}"><span>🖼️</span><span>{{ $conversation->title }}</span></a><button type="button" class="image-session-delete" data-conversation-id="{{ $conversation->id }}" title="Delete this image session">×</button></div>
      @empty
      <p class="image-history-empty">Your generated images will appear here.</p>
      @endforelse
    </div>
    <div class="image-sidebar-footer"><div class="image-user-avatar">{{ $userInitials }}</div><div><strong>{{ $userName }}</strong>@if($tokenQuota)<small data-token-quota>{{ \App\Services\ChatModelService::formatCredits($tokenQuota['used']) }} / {{ \App\Services\ChatModelService::formatCredits($tokenQuota['limit']) }} credits used</small>@endif</div></div>
  </aside>
  <div class="image-workspace-resizer" role="separator" aria-orientation="vertical" aria-label="Resize image sidebar" aria-valuemin="220" aria-valuemax="480" aria-valuenow="256" tabindex="0"></div>
  <main class="image-main">
    <header class="image-topbar"><div><h1>Image Studio</h1><span class="image-model">GPT Image</span></div>@if($activeConversationTitle)<span class="image-session-title">{{ $activeConversationTitle }}</span>@endif</header>
    <section class="image-results" id="image-results" aria-live="polite">
      <div class="image-empty" id="image-empty"><h2>Create an image</h2><p>Describe the scene, style, subject, colours, and composition you want. Each request creates one image.</p><div class="image-prompt-examples"><button type="button">A warm illustration of students collaborating in a modern library</button><button type="button">Minimal poster for an AI workshop, navy and gold, no text</button></div></div>
    </section>
    <form class="image-composer" id="image-generation-form">
      <div id="image-active-source" class="image-active-source" hidden></div>
      <div id="image-reference-previews" class="image-reference-previews" hidden></div>
      <textarea id="image-prompt" rows="1" maxlength="1000" aria-label="Describe an image to create or edit" placeholder="Describe an image to create…"></textarea>
      <div class="image-composer-row">
        <button type="button" id="image-start-new">Start new image</button>
        <select id="image-model-select" aria-label="Image model">
          @foreach($imageModels as $id => $model)
          <option value="{{ $id }}" data-supports-edits="{{ $model['supports_edits'] ? 'true' : 'false' }}" {{ $defaultImageModel === $id ? 'selected' : '' }}>{{ $model['label'] }} — {{ $model['supports_edits'] ? 'Precise' : 'Fast' }}</option>
          @endforeach
        </select>
        <button type="button" class="image-attach-button" id="image-reference-trigger" title="Add or paste PNG, JPEG, or WebP reference images">@include('partials.lsts-ai-icon', ['name' => 'attach']) <span>Add image</span></button>
        <button type="submit" id="image-generate-submit">Generate image <span>→</span></button>
      </div>
      <input type="file" id="image-reference-input" accept="image/png,image/jpeg,image/webp" multiple hidden>
    </form>
  </main>
</div>
<dialog class="image-preview" id="image-preview" aria-label="Generated image preview">
  <div class="image-preview-toolbar">
    <button type="button" id="image-preview-size" aria-pressed="false">Actual size</button>
    <form method="dialog"><button type="submit" autofocus aria-label="Close image preview">Close</button></form>
  </div>
  <div class="image-preview-stage" id="image-preview-stage" tabindex="0" aria-label="Image viewing area">
    <img id="image-preview-original" alt="">
  </div>
</dialog>
@endsection

@push('styles')
<link rel="stylesheet" href="{{ asset('css/image-workspace.css') }}?v={{ filemtime(public_path('css/image-workspace.css')) }}">
@endpush
@push('scripts')
<script src="{{ asset('js/image-workspace.js') }}?v={{ filemtime(public_path('js/image-workspace.js')) }}"></script>
@endpush
