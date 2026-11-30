<!DOCTYPE html>
<html lang="en">
<head>
<meta charset="UTF-8">
<title>@yield('page-title', 'Dashboard') — LSTS AI+</title>
<meta name="viewport" content="width=device-width, initial-scale=1.0">
@include('partials.favicon')
@include('partials.lsts-typography')
<!-- Load shared LSTS AI+ styles and admin styles with file-based cache versions. -->
<link rel="stylesheet" href="{{ asset('css/ai-plus.css') }}?v={{ filemtime(public_path('css/ai-plus.css')) }}">
<link rel="stylesheet" href="{{ asset('css/admin.css') }}?v={{ filemtime(public_path('css/admin.css')) }}">
@stack('styles')
<link rel="stylesheet" href="{{ asset('css/lsts-ai-plus.css') }}?v={{ filemtime(public_path('css/lsts-ai-plus.css')) }}">
<meta name="csrf-token" content="{{ csrf_token() }}">
@include('partials.session-timeout-monitor')
</head>
<body class="admin-body lsts-ai-ui">
<script>
  window.addEventListener('pageshow', function (event) {
    if (event.persisted) window.location.reload();
  });
</script>

<div class="admin-layout">
  <!-- Sidebar -->
  <aside class="admin-sidebar" id="adminSidebar">
    <div class="sidebar-header">
      <a href="{{ route('admin.dashboard') }}" class="sidebar-brand">
        <span class="brand-text lsts-wordmark">LSTS AI+</span>
        <span class="lsts-admin-label">Admin</span>
      </a>
    </div>

    <nav class="sidebar-nav">
      <div class="nav-section">
        <span class="nav-section-title">Overview</span>
        <a href="{{ route('admin.dashboard') }}" class="nav-item {{ request()->routeIs('admin.dashboard') ? 'active' : '' }}">
          <span class="nav-icon">@include('partials.lsts-ai-icon', ['name' => 'usage'])</span>
          <span>Dashboard</span>
        </a>
      </div>

      <div class="nav-section">
        <span class="nav-section-title">Content</span>
        <a href="{{ route('admin.prompts.index') }}" class="nav-item {{ request()->routeIs('admin.prompts.*') ? 'active' : '' }}">
          <span class="nav-icon">@include('partials.lsts-ai-icon', ['name' => 'book'])</span>
          <span>Prompt Library</span>
        </a>
        <a href="{{ route('admin.templates.index') }}" class="nav-item {{ request()->routeIs('admin.templates.*') ? 'active' : '' }}">
          <span class="nav-icon">@include('partials.lsts-ai-icon', ['name' => 'agents'])</span>
          <span>Agent Templates</span>
        </a>
        <a href="{{ route('admin.showcases.index') }}" class="nav-item {{ request()->routeIs('admin.showcases.*') ? 'active' : '' }}">
          <span class="nav-icon">@include('partials.lsts-ai-icon', ['name' => 'image'])</span>
          <span>Showcase</span>
        </a>
        <a href="{{ route('admin.faqs.index') }}" class="nav-item {{ request()->routeIs('admin.faqs.*') ? 'active' : '' }}">
          <span class="nav-icon">@include('partials.lsts-ai-icon', ['name' => 'support'])</span>
          <span>FAQ</span>
        </a>
      </div>

      <div class="nav-section">
        <span class="nav-section-title">Support</span>
        <a href="{{ route('admin.tickets.index') }}" class="nav-item {{ request()->routeIs('admin.tickets.*') ? 'active' : '' }}">
          <span class="nav-icon">@include('partials.lsts-ai-icon', ['name' => 'support'])</span>
          <span>Support Tickets</span>
          <span
            class="support-new-badge"
            id="supportNewRequestsBadge"
            data-count-url="{{ route('admin.tickets.new-count') }}"
            aria-live="polite"
            aria-label="{{ $newSupportRequestsCount }} new support requests"
            @if ($newSupportRequestsCount === 0) hidden @endif
          >New</span>
        </a>
      </div>

      <div class="nav-section">
        <span class="nav-section-title">System</span>
        <a href="{{ route('admin.users.index') }}" class="nav-item {{ request()->routeIs('admin.users.*') ? 'active' : '' }}">
          <span class="nav-icon">@include('partials.lsts-ai-icon', ['name' => 'users'])</span>
          <span>Users & Roles</span>
        </a>
        <a href="{{ route('admin.usage.index') }}" class="nav-item {{ request()->routeIs('admin.usage.*') ? 'active' : '' }}">
          <span class="nav-icon">@include('partials.lsts-ai-icon', ['name' => 'usage'])</span>
          <span>Credit Usage</span>
        </a>
        <a href="{{ route('admin.ai-plus-guide.index') }}" class="nav-item {{ request()->routeIs('admin.ai-plus-guide.*') ? 'active' : '' }}">
          <span class="nav-icon">@include('partials.lsts-ai-icon', ['name' => 'chat'])</span>
          <span>LSTS AI+ Guide</span>
        </a>
        <a href="{{ route('admin.agent-builder.index') }}" class="nav-item {{ request()->routeIs('admin.agent-builder.*') ? 'active' : '' }}">
          <span class="nav-icon">@include('partials.lsts-ai-icon', ['name' => 'agents'])</span>
          <span>Agent Builder</span>
        </a>
        <a href="{{ route('admin.ai-image.index') }}" class="nav-item {{ request()->routeIs('admin.ai-image.*') ? 'active' : '' }}">
          <span class="nav-icon">@include('partials.lsts-ai-icon', ['name' => 'image'])</span><span>Image Generation</span>
        </a>
        <a href="{{ route('admin.work-use.index') }}" class="nav-item {{ request()->routeIs('admin.work-use.*') ? 'active' : '' }}">
          <span class="nav-icon">@include('partials.lsts-ai-icon', ['name' => 'policy'])</span><span>Work-Use Monitoring</span>
        </a>
        <a href="{{ route('admin.school-knowledge.index') }}" class="nav-item {{ request()->routeIs('admin.school-knowledge.*') ? 'active' : '' }}">
          <span class="nav-icon">@include('partials.lsts-ai-icon', ['name' => 'book'])</span><span>School Knowledge Base</span>
        </a>
      </div>
    </nav>

    <div class="sidebar-footer">
      <a href="{{ route('ai-plus.index') }}" class="nav-item back-to-aiplus">
        <span class="nav-icon">←</span>
        <span>Back to LSTS AI+</span>
      </a>
      <form action="{{ route('logout') }}" method="POST">
        @csrf
        <button type="submit" class="nav-item" style="width:100%;border:0;background:transparent;color:inherit;text-align:left;cursor:pointer;">
          <span class="nav-icon">↪</span>
          <span>Log out</span>
        </button>
      </form>
    </div>
  </aside>

  <!-- Main Content -->
  <div class="admin-main">
    <!-- Topbar -->
    <header class="admin-topbar">
      <button class="sidebar-toggle" id="sidebarToggle" aria-label="Toggle sidebar">
        <svg width="20" height="20" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2">
          <line x1="3" y1="12" x2="21" y2="12"></line>
          <line x1="3" y1="6" x2="21" y2="6"></line>
          <line x1="3" y1="18" x2="21" y2="18"></line>
        </svg>
      </button>

      <div class="topbar-title">
        <h1 class="page-title">@yield('page-title', 'Dashboard')</h1>
        @hasSection('page-desc')
        <p class="page-desc">@yield('page-desc')</p>
        @endif
      </div>

      <div class="topbar-actions">
        @yield('topbar-actions')
        <div class="user-menu">
          <span class="user-name">{{ auth()->user()->name ?? 'Admin' }}</span>
          <span class="user-role">{{ auth()->user()->role ?? 'Administrator' }}</span>
        </div>
      </div>
    </header>

    <!-- Content -->
    <main class="admin-content">
      <div class="admin-wrap">
        @yield('content')
      </div>
    </main>
  </div>

  <!-- Mobile sidebar overlay -->
  <div class="sidebar-overlay" id="sidebarOverlay"></div>
</div>

<script src="{{ asset('js/web-dialogs.js') }}?v={{ filemtime(public_path('js/web-dialogs.js')) }}"></script>
@stack('scripts')
<script>
// Sidebar toggle for mobile
document.addEventListener('DOMContentLoaded', () => {
  const toggle = document.getElementById('sidebarToggle');
  const sidebar = document.getElementById('adminSidebar');
  const overlay = document.getElementById('sidebarOverlay');

  if (toggle && sidebar && overlay) {
    toggle.addEventListener('click', () => {
      sidebar.classList.toggle('open');
      overlay.classList.toggle('open');
    });
    overlay.addEventListener('click', () => {
      sidebar.classList.remove('open');
      overlay.classList.remove('open');
    });
  }

  const supportBadge = document.getElementById('supportNewRequestsBadge');
  if (supportBadge) {
    const refreshSupportBadge = async () => {
      try {
        const response = await fetch(supportBadge.dataset.countUrl, {
          headers: { Accept: 'application/json' },
          credentials: 'same-origin',
        });
        if (!response.ok) return;

        const { count } = await response.json();
        supportBadge.hidden = count < 1;
        supportBadge.setAttribute('aria-label', `${count} new support request${count === 1 ? '' : 's'}`);
      } catch (_) {
        // Keep the server-rendered badge if the background refresh fails.
      }
    };

    window.setInterval(refreshSupportBadge, 20000);
  }
});
</script>
</body>
</html>
