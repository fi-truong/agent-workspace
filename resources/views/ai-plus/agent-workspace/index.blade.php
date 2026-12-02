@extends('layouts.ai-plus')

@section('title', 'Agent Workspace — LSTS AI+')

@section('screen-class', 'lsts-ai-chat')

@section('breadcrumb', 'Agent Workspace')

@section('content')
<div class="app">
  <script>
  window.__INITIAL_MESSAGES__ = @json($initialMessages);
  window.__MY_AGENTS__ = @json($myAgents);
  window.__AGENT_CONNECTIONS__ = @json($agentConnectionSummaries);
  window.__ACTIVE_AGENT_ID__ = @json($activeAgent?->id);
  window.__SELECTED_AGENT_ID__ = @json($selectedAgentId);
  window.__SELECTED_AGENT_NAME__ = @json($selectedAgentName);
  window.__ACTIVE_CONVERSATION_ID__ = @json($activeConversationId);
  window.__AGENT_ACCESS_MESSAGE__ = @json($agentAccessMessage);
  window.__WORKSPACE_USER_ID__ = @json(auth()->id());
</script>
  <!-- Sidebar -->
  <aside class="sidebar">
    <div class="sidebar-header">
      <!-- <a href="{{ route('ai-plus.index') }}">← Back to LSTS AI+</a> -->
      <h2>Agent Workspace</h2>
    </div>

    <!-- Workspace Type Tabs -->
    <div class="workspace-tabs">
      <a href="{{ route('ai-plus.agent-workspace.index') }}" class="ws-tab {{ request()->routeIs('ai-plus.agent-workspace.index') ? 'active' : '' }}" data-behavior="new-quick-chat">
        <span class="icon">@include('partials.lsts-ai-icon', ['name' => 'chat'])</span>
        <span>Chat</span>
      </a>
      <a href="{{ route('ai-plus.agent-workspace.agents.index') }}" class="ws-tab {{ request()->routeIs('ai-plus.agent-workspace.agents.*') ? 'active' : '' }}">
        <span class="icon">@include('partials.lsts-ai-icon', ['name' => 'agents'])</span>
        <span>Agents</span>
      </a>
      @if($imageGenerationEnabled)
      <a href="{{ route('ai-plus.agent-workspace.images.index') }}" class="ws-tab">
        <span class="icon">@include('partials.lsts-ai-icon', ['name' => 'image'])</span>
        <span>Image</span>
      </a>
      @endif
    </div>

    <div class="chat-list">
      <div class="chat-list-section quick-chats-section">
        <span>Quick Chats</span>
        <div class="quick-chats-actions">
          <button type="button" class="chat-search-toggle" data-behavior="toggle-chat-search" aria-label="Search chats" title="Search chats" aria-expanded="false" aria-controls="chat-search-panel">
            @include('partials.lsts-ai-icon', ['name' => 'search'])
          </button>
          <button type="button" class="add-btn" title="New chat" data-behavior="new-quick-chat"><span aria-hidden="true">+</span> New chat</button>
        </div>
      </div>
      <div class="chat-search-panel" id="chat-search-panel" data-chat-search-panel hidden>
        <label class="sr-only" for="chat-history-search">Search chats</label>
        <div class="chat-search-input-wrap">
          <span class="chat-search-input-icon">@include('partials.lsts-ai-icon', ['name' => 'search'])</span>
          <input id="chat-history-search" class="chat-search-input" type="search" autocomplete="off" placeholder="Search chats or Agents..." data-search-url="{{ route('ai-plus.agent-workspace.conversations.search') }}">
        </div>
        <p class="chat-search-status" data-chat-search-status role="status" aria-live="polite" hidden></p>
        <div class="chat-search-results" data-chat-search-results hidden></div>
      </div>
      @foreach($quickConversations as $conv)
      <div class="chat-item-wrap">
        <a href="{{ route('ai-plus.agent-workspace.index', ['conversation_id' => $conv['id']]) }}"
           class="chat-item {{ (string) request('conversation_id') === (string) $conv['id'] ? 'active' : '' }}"
           data-conversation-id="{{ $conv['id'] }}" data-conversation-title="{{ $conv['title'] }}">
          <span class="item-icon chat">💬</span>
          <span class="title">{{ $conv['title'] }}</span>
        </a>
        <button class="conv-delete-btn" data-conversation-id="{{ $conv['id'] }}" title="Delete prompt">×</button>
      </div>
      @endforeach

      <div class="chat-list-section">
        <a href="{{ route('ai-plus.agent-workspace.agents.index') }}" class="section-link">My Agents</a>
        <a href="{{ route('ai-plus.agent-workspace.agents.index') }}" class="add-btn" title="Create agent">+</a>
      </div>
      @foreach($myAgents as $agent)
      <div class="agent-tree">
        @if($agent['is_owned'])
        <a href="{{ route('ai-plus.agent-workspace.agents.show', $agent['id']) }}" class="chat-item agent-tree-parent">
          <span class="item-icon agent">@if($agent['avatar_url'])<img src="{{ $agent['avatar_url'] }}" alt="">@else 🤖 @endif</span><span class="title">{{ $agent['title'] }}</span>
        </a>
        @else
        <a href="{{ route('ai-plus.agent-workspace.index', ['agent_id' => $agent['id']]) }}" class="chat-item agent-tree-parent" title="Start a new chat with {{ $agent['title'] }}">
          <span class="item-icon agent">@if($agent['avatar_url'])<img src="{{ $agent['avatar_url'] }}" alt="">@else 🤖 @endif</span><span class="title">{{ $agent['title'] }}</span>@if(!empty($agent['is_used_shared']))<span class="shared-agent-label">Shared</span>@endif
        </a>
        @endif
        @if(!empty($agentConversations[$agent['id']]))
        <div class="agent-conversation-list">
          @foreach($agentConversations[$agent['id']] as $conv)
          <div class="chat-item-wrap">
            <a href="{{ route('ai-plus.agent-workspace.index', ['conversation_id' => $conv['id']]) }}"
               class="chat-item agent-conversation {{ (string) request('conversation_id') === (string) $conv['id'] ? 'active' : '' }}"
               data-conversation-id="{{ $conv['id'] }}" data-conversation-title="{{ $conv['title'] }}">
              <span class="item-icon chat">💬</span><span class="title">{{ $conv['title'] }}</span>
            </a>
            <button class="conv-delete-btn" data-conversation-id="{{ $conv['id'] }}" title="Delete conversation">×</button>
          </div>
          @endforeach
        </div>
        @endif
      </div>
      @endforeach

      @if($recentArtifacts->isNotEmpty())
      <div class="chat-list-section">Recent files</div>
      @foreach($recentArtifacts as $artifact)
      <div class="chat-item-wrap artifact-item-wrap" data-artifact-id="{{ $artifact->id }}">
        <a href="{{ route('ai-plus.artifacts.download', $artifact) }}" class="chat-item">
          <span class="item-icon chat">📄</span><span class="title">{{ $artifact->name }}</span>
        </a>
        <button class="conv-delete-btn artifact-delete-btn" data-artifact-id="{{ $artifact->id }}" title="Delete file" aria-label="Delete {{ $artifact->name }}">×</button>
      </div>
      @endforeach
      @endif

      @if($recentEmailDrafts->isNotEmpty())
      <div class="chat-list-section">Email drafts</div>
      @foreach($recentEmailDrafts as $draft)
      <div class="chat-item"><span class="item-icon chat">✉️</span><span class="title">{{ $draft->subject }}</span></div>
      @endforeach
      @endif

      </div>

    <div class="sidebar-footer">
      <div class="user-info">
        <div class="user-avatar">{{ $userInitials }}</div>
        <div class="user-details">
          <div class="user-name">{{ $userName }}</div>
          <div class="user-quota" data-token-quota>
            @if($tokenQuota)
            <span data-token-quota-text>{{ \App\Services\ChatModelService::formatCredits($tokenQuota['used']) }} / {{ \App\Services\ChatModelService::formatCredits($tokenQuota['limit']) }} credits used (in {{ $tokenQuota['month_name'] }})</span>
            <div class="quota-bar"><div class="quota-fill" data-token-quota-fill style="width: {{ $tokenQuota['percentage'] }}%"></div></div>
            @endif
          </div>
        </div>
      </div>
    </div>
  </aside>

  <div class="workspace-resizer" role="separator" aria-orientation="vertical" aria-label="Resize chat sidebar" tabindex="0"></div>

  <!-- Main Content -->
  <main class="main">
    <!-- Top Bar -->
    <div class="topbar">
      <!-- <div class="topbar-left">
        <div class="workspace-title">
          <h1 class="page-title">New Conversation</h1>
          <span class="ws-type-badge">Chat</span>
        </div>
      </div> -->
      <div class="topbar-left">
        @php
          $headerAgentId = $activeConversationId ? $activeAgent?->id : $selectedAgentId;
          $headerConnections = $agentConnectionSummaries[$headerAgentId] ?? [];
        @endphp
        @if($activeConversationTitle)
        <div class="active-agent-breadcrumb">
          @if($activeAgent)
          <span class="agent-breadcrumb-name">@if($activeAgent->avatar_url)<img src="{{ $activeAgent->avatar_url }}" alt="">@else 🤖 @endif {{ $activeAgent->title }}</span>
          <button type="button" class="agent-exit-btn" data-behavior="leave-agent" title="Leave this Agent and start a regular chat" aria-label="Leave this Agent">×</button>
          <span class="agent-breadcrumb-sep">→</span>
          <span class="agent-breadcrumb-prompt">{{ $activeConversationTitle }}</span>
          @else
          <span class="conversation-breadcrumb-name">💬 {{ $activeConversationTitle }}</span>
          @endif
        </div>
        @endif
        <div class="connected-agent-summary" data-connected-agents @if(empty($headerConnections)) hidden @endif tabindex="0" role="group" aria-label="Connected Agents">
          <span class="connected-agent-label">Available specialists:</span>
          <span data-connected-agent-names>{{ implode(' · ', array_column($headerConnections, 'title')) }}</span>
        </div>
        <div class="model-routing-summary" data-agent-model-routing hidden aria-label="Models used in this Agent conversation">
          <span>Coordinator model: <strong data-coordinator-model>GPT-6 Luna</strong></span>
          <span aria-hidden="true">·</span>
          <label class="specialist-model-control">Specialist model:
            <select id="specialist-model" aria-label="Model for connected Agents" title="1,000 Luna tokens = 1 credit; 1,000 Sol tokens = 20 credits. Applies to all connected Agents used in this conversation.">
              @foreach($chatModels as $modelId => $details)
              <option value="{{ $modelId }}" @selected($activeSpecialistModel === $modelId)>{{ $details['label'] }} · {{ $details['multiplier'] }}× credits</option>
              @endforeach
            </select>
          </label>
        </div>
      </div>
      <div class="topbar-right">
        @if($activeConversationId)
        <button class="icon-btn move-conversation-btn" data-behavior="move-conversation" title="Move conversation" aria-label="Move conversation">@include('partials.lsts-ai-icon', ['name' => 'move'])</button>
        @endif
        <button class="icon-btn" data-behavior="export-chat" data-conversation-action title="Export conversation" aria-label="Export conversation" @unless($activeConversationId) hidden @endunless>@include('partials.lsts-ai-icon', ['name' => 'download'])</button>
      </div>
    </div>

    <!-- Empty State for new chat -->
    <div class="empty-state">
      <h1>Start a conversation</h1>
      <p>Ask a question, attach a document, or choose an Agent for work you do regularly.</p>

      <div class="quick-actions">
        <a class="quick-btn" href="{{ route('ai-plus.agent-workspace.agents.index') }}">
          <span class="icon">@include('partials.lsts-ai-icon', ['name' => 'agents'])</span>
          <span class="label">Use an Agent</span>
          <span class="desc">Choose from your saved Agents</span>
        </a>
        @foreach($quickActions as $action)
        <button class="quick-btn" type="button" data-behavior="quick-{{ \Illuminate\Support\Str::slug($action['label']) }}">
          <span class="icon">{{ $action['icon'] }}</span>
          <span class="label">{{ $action['label'] }}</span>
          <span class="desc">{{ $action['desc'] }}</span>
        </button>
        @endforeach
        @if(\App\Support\AgentBuilderAccess::allows(auth()->user()))
        <a class="quick-btn" href="{{ route('ai-plus.agent-builder.index') }}">
          <span class="icon">@include('partials.lsts-ai-icon', ['name' => 'agents'])</span>
          <span class="label">Build with AI</span>
          <span class="desc">Answer a few questions, then review a draft</span>
        </a>
        @endif
      </div>
    </div>

    <!-- Input Area -->
    <div class="input-area">
      <div class="input-wrapper">
        <div class="input-box">
          <textarea aria-label="Message" placeholder="Type your message, or describe what you want to build..." rows="1" wrap="soft"></textarea>
          <div class="input-actions">
            <button type="button" class="attach-btn" title="Attach files" aria-label="Attach files">@include('partials.lsts-ai-icon', ['name' => 'attach'])</button>
            <div class="composer-actions-right">
              <div class="model-selector">
                <select id="chat-model" aria-label="Chat model" title="1,000 Luna tokens = 1 credit; 1,000 Sol tokens = 20 credits. This is the main chat model. Connected Agents use the specialist model.">
                  @foreach($chatModels as $modelId => $details)
                  <option value="{{ $modelId }}" @selected($activeChatModel === $modelId)>{{ $details['label'] }} · {{ $details['multiplier'] }}× credits</option>
                  @endforeach
                </select>
              </div>
              <button type="button" class="send-btn" title="Send message" aria-label="Send message">
                <svg class="send-icon" aria-hidden="true" width="20" height="20" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><path d="M12 19V5m-7 7 7-7 7 7"/></svg>
                <span class="send-spinner" aria-hidden="true"></span>
              </button>
            </div>
          </div>
        </div>
        <input type="file" id="chat-image-input" accept="image/png,image/jpeg,image/gif,image/webp,.html,.js,.jsx,.mjs,.cjs,.css,.ts,.tsx,.json,.xml,.md,.php,.py,.java,.sql,.yaml,.yml,.sh,.bash,.c,.h,.cpp,.hpp,.cs,.go,.rb,.pdf,.doc,.docx,.xls,.xlsx,.ppt,.pptx,.txt,.csv" multiple style="display:none;">
        <div class="input-hint">
          LSTS AI+ is for LSTS-related work • <a href="{{ route('ai-plus.ai-policy.index') }}">Read the AI policy</a> • Scanned PDFs: up to {{ config('openai.pdf_scan_max_pages') }} pages; for longer files, specify pages to read (for example, “pages 12–15”) to reduce token use • Press Enter to send, Shift+Enter for new line • Public links are read automatically • Your data is protected by PII filtering • Server upload limits may apply • Source code files are read as text and never executed; code context is limited to 20,000 characters per file
        </div>
      </div>
    </div>
  </main>
</div>

<div class="export-modal-overlay" id="export-file-modal" hidden>
  <form class="export-modal" id="export-file-form">
    <div class="export-modal-header"><div><h3>Export conversation</h3><p>Prepare the full chat history for download.</p></div><button type="button" class="export-modal-close" data-behavior="close-export-modal" aria-label="Close">×</button></div>
    <div class="export-modal-body">
      <label>File format<select name="format"><option value="word">Word (.docx)</option><option value="excel">Excel (.xlsx)</option><option value="powerpoint">PowerPoint (.pptx)</option><option value="pdf">PDF (.pdf)</option><option value="html">HTML (.html)</option></select></label>
      <label>File name <input name="filename" maxlength="120" placeholder="Leave blank for a smart name"></label>
      <label>Language<select name="language"><option value="source">Keep original language</option><option value="vi">Vietnamese</option><option value="en">English</option></select></label>
      <label>Document template<select name="template"><option value="standard">Standard document</option><option value="report">Formal report</option><option value="lesson_plan">Lesson plan</option><option value="meeting_minutes">Meeting minutes</option><option value="budget">Budget</option></select></label>
      <p class="export-modal-note">Every User and LSTS AI+ message in this conversation will be included in order. This uses AI tokens to improve formatting.</p>
    </div>
    <div class="export-modal-actions"><button type="button" class="export-cancel" data-behavior="close-export-modal">Cancel</button><button type="submit" class="export-submit">Create file</button></div>
  </form>
</div>

@if($activeConversationId)
<div class="export-modal-overlay" id="move-conversation-modal" hidden>
  <form class="export-modal move-conversation-modal" id="move-conversation-form">
    <div class="export-modal-header"><div><h3>Move conversation</h3><p>Messages stay exactly as they are. The selected Agent applies to future messages only.</p></div><button type="button" class="export-modal-close" data-behavior="close-move-modal" aria-label="Close">×</button></div>
    <div class="export-modal-body move-conversation-body">
      <label>Conversation location
        <select name="agent_id" id="move-conversation-agent">
          <option value="">Quick Chat — no Agent</option>
          @foreach($myAgents as $agent)
          <option value="{{ $agent['id'] }}" @selected($activeAgent?->id === $agent['id'])>{{ $agent['title'] }}@if(!empty($agent['is_used_shared'])) (Shared)@endif</option>
          @endforeach
        </select>
      </label>
      <p class="export-modal-note">When moved to Quick Chat, no Agent instructions or Knowledge files will be used in new replies.</p>
    </div>
    <div class="export-modal-actions"><button type="button" class="export-cancel" data-behavior="close-move-modal">Cancel</button><button type="submit" class="export-submit">Move conversation</button></div>
  </form>
</div>
@endif
@endsection

@push('styles')
<style>
  /* Agent Workspace specific styles - uses theme variables for full theme support */
  .app{display:flex;height:100%;background: var(--body-bg);}

  /* Sidebar */
  .sidebar{width:var(--workspace-sidebar-width, 300px);background: var(--page-bg);border-right:1px solid var(--surface-border);display:flex;flex-direction:column;flex-shrink:0;}
  .workspace-resizer{width:8px;flex:0 0 8px;cursor:col-resize;position:relative;background:var(--page-bg);z-index:2;touch-action:none;}
  .workspace-resizer::after{content:"";position:absolute;top:0;bottom:0;left:3px;width:2px;background:transparent;transition:background .15s;}
  .workspace-resizer:hover::after,.workspace-resizer.is-resizing::after,.workspace-resizer:focus-visible::after{background:var(--gold);}
  body.workspace-resizing{cursor:col-resize;user-select:none;}
  .sidebar-header{padding:20px;border-bottom:1px solid var(--surface-border);}
  .sidebar-header a{color: var(--text-soft);font-size:15px;text-decoration:none;display:flex;align-items:center;gap:6px;}
  .sidebar-header a:hover{color: var(--text-main);}
  .sidebar-header h2{color: var(--page-header-text);font-family:var(--lsts-font);font-weight:600;font-size:20px;margin-top:12px;}

  /* Workspace Tabs */
  .workspace-tabs{padding:16px 12px 12px;display:flex;gap:8px;}
  .ws-tab{flex:1;padding:10px 12px;background: var(--chip-bg);border:1px solid var(--chip-border);border-radius:8px;color: var(--chip-text);font-size:14px;font-weight:500;cursor:pointer;text-decoration:none;display:flex;flex-direction:column;align-items:center;gap:4px;transition: all 0.15s;}
  .ws-tab:hover{background: var(--surface);color: var(--text-main);}
  .ws-tab.active{background: var(--chip-active-bg);color: var(--chip-active-text);border-color: var(--chip-active-bg);}
  .ws-tab .icon{font-size:18px;}

  /* Chat List */
  .sr-only{position:absolute;width:1px;height:1px;padding:0;margin:-1px;overflow:hidden;clip:rect(0,0,0,0);white-space:nowrap;border:0;}
  .chat-list{flex:1;overflow-y:auto;padding:0 12px 16px;}
  .chat-list-section{color: var(--text-soft);font-size:13px;font-weight:500;text-transform:uppercase;letter-spacing:0.08em;padding:16px 8px 8px;display:flex;justify-content:space-between;align-items:center;}
  .quick-chats-actions{display:flex;align-items:center;gap:6px;}
  .quick-chats-section .add-btn{font-size:13px;white-space:nowrap;}
  .chat-search-toggle{width:32px;height:32px;display:grid;place-items:center;padding:0;border:1px solid transparent;border-radius:7px;background:transparent;color:var(--text-soft);cursor:pointer;transition:background .15s,color .15s,border-color .15s;}
  .chat-search-toggle .lsts-icon{width:17px;height:17px;}
  .chat-search-toggle:hover,.chat-search-toggle[aria-expanded="true"]{background:var(--input-bg);border-color:var(--surface-border);color:var(--topbar-link,var(--gold-light));}
  .chat-search-toggle:focus-visible,.chat-search-input:focus-visible{outline:2px solid var(--navy);outline-offset:2px;}
  .chat-search-panel{padding:0 8px 10px;}
  .chat-search-panel[hidden],.chat-search-status[hidden],.chat-search-results[hidden]{display:none;}
  .chat-search-input-wrap{position:relative;}
  .chat-search-input-icon{position:absolute;left:11px;top:50%;transform:translateY(-50%);display:flex;color:var(--text-soft);pointer-events:none;}
  .chat-search-input-icon .lsts-icon{width:16px;height:16px;}
  .chat-search-input{width:100%;box-sizing:border-box;padding:9px 10px 9px 34px;border:1px solid var(--input-border);border-radius:8px;background:var(--input-bg);color:var(--text-main);font:inherit;font-size:13px;}
  .chat-search-input::placeholder{color:var(--text-soft);opacity:.85;}
  .chat-search-status{margin:8px 2px;color:var(--text-soft);font-size:12px;line-height:1.4;}
  .chat-search-results{display:flex;flex-direction:column;gap:6px;}
  .chat-search-result{display:flex;flex-direction:column;gap:4px;padding:9px 10px;border:1px solid var(--surface-border);border-radius:8px;background:var(--page-bg);text-decoration:none;transition:background .15s,border-color .15s;}
  .chat-search-result:hover{background:var(--input-bg);border-color:var(--topbar-border);}
  .chat-search-result-title{overflow:hidden;color:var(--text-main);font-size:14px;font-weight:600;line-height:1.35;text-overflow:ellipsis;white-space:nowrap;}
  .chat-search-result-meta{display:block;overflow:hidden;color:var(--text-soft);font-size:11px;line-height:1.35;text-overflow:ellipsis;white-space:nowrap;}
  .chat-search-result-excerpt{display:-webkit-box;overflow:hidden;color:var(--text-main);font-size:12px;line-height:1.45;overflow-wrap:anywhere;-webkit-box-orient:vertical;-webkit-line-clamp:3;}
  .chat-search-more{width:100%;padding:9px 10px;border:1px solid var(--surface-border);border-radius:8px;background:transparent;color:var(--topbar-link,var(--gold-light));font:inherit;font-size:13px;font-weight:600;cursor:pointer;}
  .chat-search-more:hover:not(:disabled){background:var(--input-bg);}
  .chat-search-more:disabled{cursor:wait;opacity:.7;}
  .chat-list.chat-search-active>:not(.quick-chats-section):not(.chat-search-panel){display:none;}
  .section-link{color: var(--text-soft);text-decoration:none;transition:color 0.15s;}
  .section-link:hover{color: var(--topbar-link, var(--gold-light));}
  .add-btn{background:none;border:none;color: var(--text-soft);cursor:pointer;font-size:16px;padding:0;}
  .add-btn:hover{color: var(--gold-light);}
  .chat-item{padding:10px 12px;border-radius:8px;cursor:pointer;text-decoration:none;display:flex;align-items:center;gap:10px;transition: background 0.15s;}
  .chat-item:hover{background: var(--input-bg);}
  .chat-item.active{background: var(--surface);}
  .chat-item-wrap{position:relative;}
  .chat-item-wrap .chat-item{width:100%;box-sizing:border-box;padding-right:32px;}
  .conv-delete-btn{position:absolute;top:6px;right:8px;width:22px;height:22px;border-radius:50%;border:none;background:transparent;color:var(--text-soft);cursor:pointer;font-size:16px;line-height:1;display:none;align-items:center;justify-content:center;}
  .chat-item-wrap:hover .conv-delete-btn{display:flex;}
  .conv-delete-btn:hover{background:rgba(220,53,69,0.15);color:#dc3545;}
  .agent-tree{margin-bottom:4px;}
  .agent-conversation-list{margin:0 0 4px 19px;border-left:1px solid var(--surface-border);padding-left:5px;}
  .agent-conversation{padding-top:8px;padding-bottom:8px;}
  .agent-conversation .item-icon{width:22px;height:22px;font-size:12px;}
  .item-icon{width:28px;height:28px;border-radius:6px;background: var(--chip-bg);display:flex;align-items:center;justify-content:center;font-size:14px;flex-shrink:0;}
  .item-icon.chat{background: var(--navy-light);}
  .item-icon.agent{background: linear-gradient(135deg, var(--gold) 0%, #E5AB45 100%);}
  .item-icon.workflow{background: var(--sage);}
  .chat-item .title{color: var(--text-main);font-size:16px;white-space:nowrap;overflow:hidden;text-overflow:ellipsis;flex:1;}

  /* Sidebar Footer */
  .sidebar-footer{padding:16px 20px;border-top:1px solid var(--surface-border);}
  .user-info{display:flex;align-items:center;gap:10px;}
  .user-avatar{width:36px;height:36px;border-radius:50%;background: var(--navy-light);display:flex;align-items:center;justify-content:center;color:#fff;font-weight:600;font-size:16px;}
  .item-icon.agent{overflow:hidden;}.item-icon.agent img{width:100%;height:100%;object-fit:cover;border-radius:6px;display:block}.agent-breadcrumb-name{display:inline-flex;align-items:center;gap:6px}.agent-breadcrumb-name img{width:27px;height:27px;object-fit:cover;border-radius:7px;}
  .shared-agent-label{margin-left:auto;padding:2px 5px;border-radius:5px;background:rgba(35,95,78,.12);color:var(--sage-deep,#235f4e);font-size:11px;font-weight:700;text-transform:uppercase;letter-spacing:.04em}
  .user-details{flex:1;min-width:0;}
  .user-name{color: var(--page-header-text);font-size:16px;font-weight:500;}
  .user-quota{color: var(--text-soft);font-size:14px;display:flex;align-items:center;gap:4px;}
  .quota-bar{height:4px;background: var(--chip-border);border-radius:2px;width:60px;overflow:hidden;margin-top:2px;}
  .quota-fill{height:100%;background: var(--gold);border-radius:2px;}

  /* Main */
  .main{flex:1;display:flex;flex-direction:column;background: var(--body-bg);min-width:0;}

  /* Topbar */
  .topbar{padding:16px 24px;background: var(--topbar-bg);border-bottom:1px solid var(--topbar-border);display:flex;align-items:center;justify-content:space-between;flex-shrink:0;position:relative;}
  .workspace-title{display:flex;align-items:center;gap:10px;}
  .workspace-title h1{font-size:18px;font-weight:600;color: var(--text-main);margin:0;}
  .ws-type-badge{padding:4px 10px;background: var(--input-bg);border:1px solid var(--input-border);border-radius:6px;font-size:13px;font-family:var(--lsts-font);color: var(--text-soft);}
  .model-selector{min-width:0;max-width:100%;box-sizing:border-box;padding:8px;background:var(--surface);border-radius:8px;font-size:15px;color:var(--text-main);display:flex;align-items:center;}
  .model-selector select{min-width:0;max-width:100%;border:0;background:var(--surface);color:var(--text-main);font:inherit;cursor:pointer;text-overflow:ellipsis;}
  .model-selector select:focus-visible{outline:2px solid var(--navy);outline-offset:2px;}
  .model-selector select:disabled{cursor:wait;opacity:.7;}
  .topbar-left{display:flex;flex-direction:column;align-items:flex-start;gap:6px;min-width:0;flex:1;}
  .connected-agent-summary{max-width:100%;box-sizing:border-box;white-space:nowrap;overflow-x:auto;scrollbar-width:thin;color:var(--text-main);font-size:14px;line-height:1.6;}
  .connected-agent-summary[hidden]{display:none;}
  .model-routing-summary{display:flex;align-items:center;gap:6px;max-width:100%;box-sizing:border-box;white-space:nowrap;overflow-x:auto;scrollbar-width:thin;color:var(--text-soft);font-size:14px;line-height:1.6;}
  .model-routing-summary[hidden]{display:none;}
  .model-routing-summary strong{color:var(--text-main);font-weight:600;}
  .specialist-model-control{display:inline-flex;align-items:center;gap:5px;white-space:nowrap;}
  .specialist-model-control select{min-width:0;max-width:170px;padding:3px 6px;border:1px solid var(--input-border);border-radius:6px;background:var(--surface);color:var(--text-main);font:inherit;cursor:pointer;text-overflow:ellipsis;}
  .specialist-model-control select:focus-visible{outline:2px solid var(--navy);outline-offset:2px;}
  .specialist-model-control select:disabled{cursor:wait;opacity:.7;}
  .connected-agent-label{color:var(--text-soft);font-weight:600;margin-right:4px;}
  .connected-agent-summary:focus-visible{outline:2px solid var(--navy);outline-offset:2px;border-radius:3px;}
  .active-agent-breadcrumb{display:flex;align-items:center;gap:8px;max-width:100%;}
  .agent-breadcrumb-name{display:inline-flex;align-items:center;gap:6px;padding:6px 12px;background: linear-gradient(135deg, var(--gold) 0%, #E5AB45 100%);color:#fff;border-radius:8px;font-size:15px;font-weight:500;white-space:nowrap;}
  .agent-exit-btn{width:22px;height:22px;padding:0;border:0;border-radius:50%;background:var(--chip-bg);color:var(--text-soft);font-size:16px;line-height:1;cursor:pointer;display:inline-flex;align-items:center;justify-content:center;flex:0 0 auto;}
  .agent-exit-btn:hover{background:rgba(220,53,69,.14);color:#c43c3c;}
  .agent-breadcrumb-sep{color:var(--text-soft,#5B6B7C);font-size:16px;}
  .agent-breadcrumb-prompt{color:var(--text-main);font-size:15px;white-space:nowrap;}
  .conversation-breadcrumb-name{display:inline-block;padding:6px 12px;background:var(--input-bg);border:1px solid var(--input-border);color:var(--text-main);border-radius:8px;font-size:15px;white-space:nowrap;}
  .topbar-right{display:flex;align-items:center;gap:8px;flex-shrink:0;margin-left:16px;}
  .icon-btn{width:36px;height:36px;border-radius:8px;border:1px solid var(--topbar-border);background: var(--topbar-bg);cursor:pointer;display:flex;align-items:center;justify-content:center;color: var(--topbar-crumb);font-size:16px;transition: background 0.15s;}
  .topbar-right .icon-btn[hidden]{display:none;}
  .icon-btn:hover{background: var(--surface);color: var(--topbar-link);}
  .move-conversation-btn{font-size:20px;font-weight:600;line-height:1;}
  .export-modal-overlay{position:fixed;inset:0;z-index:2000;background:rgba(20,37,32,.46);display:flex;align-items:center;justify-content:center;padding:20px;}
  .export-modal-overlay[hidden]{display:none;}.export-modal{width:min(100%,500px);background:var(--card-bg);border:1px solid var(--line);border-radius:16px;box-shadow:0 22px 50px rgba(0,0,0,.22);overflow:hidden;}.export-modal-header{padding:20px 22px 14px;display:flex;justify-content:space-between;gap:16px;border-bottom:1px solid var(--line)}.export-modal-header h3{margin:0;color:var(--text-main);font:600 21px var(--lsts-font)}.export-modal-header p,.export-modal-note{margin:5px 0 0;color:var(--text-soft);font-size:15px}.export-modal-close{border:0;background:transparent;font-size:25px;color:var(--text-soft);cursor:pointer}.export-modal-body{padding:18px 22px;display:grid;grid-template-columns:1fr 1fr;gap:14px}.export-modal-body label{display:flex;flex-direction:column;gap:6px;color:var(--text-main);font-size:15px;font-weight:600}.export-modal-body input,.export-modal-body select{min-width:0;box-sizing:border-box;width:100%;padding:9px 10px;border:1px solid var(--input-border);border-radius:8px;background:var(--input-bg);color:var(--input-text);font:16px inherit}.export-modal-body label:nth-child(2),.export-modal-note{grid-column:1/-1}.export-modal-actions{padding:14px 22px 20px;display:flex;justify-content:flex-end;gap:10px}.export-modal-actions button{border-radius:8px;padding:9px 14px;font:600 16px inherit;cursor:pointer}.export-cancel{border:1px solid var(--input-border);background:transparent;color:var(--text-main)}.export-submit{border:0;background:var(--navy);color:#fff}.export-submit:disabled{opacity:.6;cursor:wait;}
  .move-conversation-body{grid-template-columns:1fr;}.move-conversation-body .export-modal-note{grid-column:auto;line-height:1.45;}

  /* Empty State */
  .empty-state{flex:1;display:flex;flex-direction:column;align-items:center;justify-content:center;padding:40px;text-align:center;}
  .empty-icon{width:auto;min-width:80px;height:auto;padding:16px 28px;border-radius:20px;background: linear-gradient(135deg, var(--navy) 0%, var(--navy-light) 100%);display:flex;align-items:center;justify-content:center;color: var(--gold-light);font-family:var(--lsts-font);font-size:32px;font-weight:600;margin-bottom:24px;white-space:nowrap;}
  .empty-state h3{font-family:var(--lsts-font);font-size:28px;font-weight:600;color: var(--section-title);margin-bottom:12px;}
  .empty-state p{color: var(--text-soft);font-size:17px;max-width:480px;margin-bottom:32px;}
  .quick-actions{display:flex;justify-content:center;flex-wrap:wrap;gap:12px;margin:0 auto;max-width:720px;width:100%;}
  .quick-btn{box-sizing:border-box;flex:0 1 220px;min-width:min(100%,180px);padding:16px 20px;background: var(--surface);border:1px solid var(--surface-border);border-radius:12px;font-size:16px;color: var(--text-main);cursor:pointer;text-decoration:none;display:flex;flex-direction:column;align-items:center;gap:8px;transition: border-color 0.15s, background 0.15s;}
  .quick-btn:hover{border-color: var(--navy);background: var(--input-bg);}
  .quick-btn .icon{font-size:24px;}
  .quick-btn .label{font-weight:500;}
  .quick-btn .desc{font-size:14px;color: var(--text-soft);}

  /* Input Area */
  .input-area{padding:20px 24px 24px;background: var(--body-bg);flex-shrink:0;position:relative;z-index:10;}
  .input-wrapper{max-width:760px;margin:0 auto;}
  .input-box{display:flex;flex-direction:column;align-items:stretch;gap:8px;background: var(--surface);border:1px solid var(--surface-border);border-radius:14px;padding:12px 16px;transition: border-color 0.15s, box-shadow 0.15s;}
  .input-box:focus-within{border-color: var(--navy);box-shadow: 0 0 0 3px rgba(31,56,100,0.1);}
  /* The composer sits at the bottom of a flex layout, so the browser's native
     resize handle appears to grow upward. Content-driven auto-grow is clearer. */
  .input-box textarea{width:100%;min-width:0;box-sizing:border-box;border:none;outline:none;resize:none;overflow-x:hidden;overflow-y:auto;overflow-wrap:anywhere;white-space:pre-wrap;font-family: inherit;font-size:17px;line-height:1.5;min-height:40px;max-height:400px;color: var(--text-main);background: transparent;}
  .input-box textarea::placeholder{color: var(--text-soft);}
  .input-actions{display:flex;align-items:center;justify-content:space-between;gap:8px;}
  .composer-actions-right{display:flex;align-items:center;justify-content:flex-end;gap:8px;min-width:0;}
  .attach-btn{width:32px;height:32px;flex-shrink:0;border-radius:8px;border:none;background: transparent;cursor:pointer;display:flex;align-items:center;justify-content:center;color: var(--text-soft);font-size:18px;transition: background 0.15s, color 0.15s;}
  .attach-btn:hover{background: var(--input-bg);color: var(--text-main);}
  .image-generate-btn{padding:7px 10px;border:1px solid var(--input-border);border-radius:8px;background:var(--input-bg);color:var(--text-main);font:600 14px inherit;cursor:pointer;white-space:nowrap;}
  .image-generate-btn:hover{border-color:var(--navy);}
  .image-generate-btn:disabled{opacity:.55;cursor:wait;}
  .send-btn{width:36px;height:36px;padding:0;flex-shrink:0;background: var(--navy);color:#fff;border:none;border-radius:50%;cursor:pointer;display:flex;align-items:center;justify-content:center;transition: background 0.15s;}
  .send-btn:hover{background: var(--navy-light);}
  .send-btn:disabled{opacity:.6;cursor:wait;}
  .send-btn:focus-visible,.attach-btn:focus-visible{outline:2px solid var(--navy);outline-offset:3px;}
  .send-spinner{display:none;width:16px;height:16px;border:2px solid currentColor;border-right-color:transparent;border-radius:50%;animation:composer-spin .8s linear infinite;}
  .send-btn[aria-busy="true"] .send-icon{display:none;}
  .send-btn[aria-busy="true"] .send-spinner{display:block;}
  @keyframes composer-spin{to{transform:rotate(360deg);}}
  @media (prefers-reduced-motion: reduce){.send-spinner{animation:none;}}
  .input-hint{text-align:center;margin-top:10px;font-size:14px;color: var(--text-soft);}
  .input-hint a{color:var(--navy);font-weight:600;}
  #chat-image-preview img{max-width:100%;}
  /* Markdown trong bubble AI */
  [style*="align-self:flex-start"] p{margin:0 0 8px;}
  [style*="align-self:flex-start"] p:last-child{margin-bottom:0;}
  [style*="align-self:flex-start"] ul,[style*="align-self:flex-start"] ol{margin:0 0 8px;padding-left:20px;}
  [style*="align-self:flex-start"] li{margin-bottom:4px;}
  [style*="align-self:flex-start"] h1,[style*="align-self:flex-start"] h2,[style*="align-self:flex-start"] h3{font-size:16px;font-weight:600;margin:10px 0 6px;}
  [style*="align-self:flex-start"] code{background:var(--paper);border:1px solid var(--line);border-radius:4px;padding:1px 5px;font-family:var(--lsts-font);font-size:14px;}
  [style*="align-self:flex-start"] pre{background:var(--navy-deep);color:#CCE3DE;padding:12px;border-radius:8px;overflow-x:hidden;white-space:pre-wrap;overflow-wrap:anywhere;word-break:break-word;margin:8px 0;}
  [style*="align-self:flex-start"] pre code{background:transparent;border:none;padding:0;color:inherit;white-space:inherit;overflow-wrap:inherit;word-break:inherit;}
  [style*="align-self:flex-start"] table{border-collapse:collapse;margin:8px 0;}
  [style*="align-self:flex-start"] th,[style*="align-self:flex-start"] td{border:1px solid var(--line);padding:6px 10px;font-size:15px;}
  [style*="align-self:flex-start"] th{background:var(--paper);font-weight:600;}
  .chat-msg-wrap .chat-bubble a{color:var(--navy);text-decoration:underline;text-underline-offset:2px;}
  [data-theme="teal"] .chat-msg-wrap .chat-bubble a{color:#B0EDE1;}
  .chat-msg-wrap .chat-bubble a:hover{color:#8A5C10;}
  [data-theme="teal"] .chat-msg-wrap .chat-bubble a:hover{color:#F0C878;}
  [style*="align-self:flex-start"] blockquote{border-left:3px solid var(--sage);margin:8px 0;padding-left:12px;color:var(--text-soft);}
  #chat-messages{width:100%;min-width:0;max-width:100%;box-sizing:border-box;overflow-x:hidden;}
  .chat-msg-wrap{min-width:0;max-width:85%;}
  .chat-bubble{min-width:0;max-width:100%;box-sizing:border-box;overflow-wrap:anywhere;word-break:normal;}
  .chat-bubble pre{display:block;width:100%;min-width:0;max-width:100%;box-sizing:border-box;overflow-x:hidden;white-space:pre-wrap;overflow-wrap:anywhere;word-break:break-word;}
  .chat-bubble table{display:block;max-width:100%;overflow-x:auto;}
  .chat-bubble img{max-width:100%;height:auto;}

  @media (max-width: 860px){
    .sidebar{width:260px;}
    .workspace-resizer{display:none;}
  }
</style>
@endpush

@push('scripts')
<script src="https://cdn.jsdelivr.net/npm/marked@12.0.2/marked.min.js"></script>
<script src="{{ asset('js/agent-workspace-chat.js') }}?v={{ filemtime(public_path('js/agent-workspace-chat.js')) }}"></script>
@endpush

@include('ai-plus.agent-workspace.agents._agent-form-modal')
