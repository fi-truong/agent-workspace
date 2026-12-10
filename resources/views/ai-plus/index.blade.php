@extends('layouts.app')

@section('title', 'LSTS AI+')

@section('content')

  <header class="hero">
    <div class="wrap">
      <div class="hero-intro">
        <h1 class="title christmas-wordmark" aria-label="LSTS AI+">
          <span class="christmas-word" aria-hidden="true">
            <span class="christmas-letter christmas-letter-l">L</span>
            <span class="christmas-letter christmas-letter-s">S</span>
            <span class="christmas-letter christmas-letter-t">T</span>
            <span class="christmas-letter christmas-letter-s">S</span>
          </span>
          <span class="christmas-word" aria-hidden="true">
            <span class="christmas-letter christmas-letter-a">A<span class="christmas-hat"><span class="christmas-hat-pom"></span></span></span>
            <span class="christmas-letter christmas-letter-i">I<span class="christmas-star"></span></span>
            <span class="christmas-letter christmas-letter-plus">+<span class="christmas-holly"><span class="christmas-berries"></span></span></span>
          </span>
        </h1>
        <p class="sub">AI tools for teaching and school operations</p>
      </div>
      <figure class="hero-quote">
        <blockquote>“{{ $homepageQuote['text'] }}”</blockquote>
        <figcaption>
          <span class="hero-quote-name">{{ $homepageQuote['name'] }}</span>
          <span class="hero-quote-role">{{ $homepageQuote['role'] }}</span>
        </figcaption>
      </figure>
    </div>
  </header>

  <section id="create">
    <div class="wrap">
      <div class="section-head">
        <h2>Create</h2>
      </div>
      <p class="section-desc">Build an Agent from scratch or start with an existing Agent, prompt, or template.</p>
      <div class="grid cols-3">
        @foreach($createCards as $card)
        <a class="card" href="{{ $card['url'] }}" aria-labelledby="home-card-{{ $card['icon'] }}">
          <div class="icon">
            @include('partials.lsts-ai-icon', ['name' => match ($card['icon']) {
              'AW' => 'chat', 'PL' => 'book', 'AT' => 'agents', 'SH' => 'users',
              'SU' => 'support', 'PG' => 'policy', 'MU' => 'usage', default => 'file',
            }])
          </div>
          <h3 id="home-card-{{ $card['icon'] }}">{{ $card['title'] }}</h3>
          <p>{{ $card['description'] }}</p>
          @if(!empty($card['strip']))
          <div class="strip">
            @foreach($card['strip'] as $tag)
              <span>{{ $tag }}</span>
            @endforeach
          </div>
          @endif
          <span class="cta">{{ $card['ctaLabel'] }} <span class="arrow" aria-hidden="true">→</span></span>
        </a>
        @endforeach
      </div>
    </div>
  </section>

  <section id="community">
    <div class="wrap">
      <div class="section-head">
        <h2>Community</h2>
      </div>
      <div class="grid cols-2">
        @foreach($communityCards as $card)
        <a class="card" href="{{ $card['url'] }}" aria-labelledby="home-card-{{ $card['icon'] }}">
          <div class="icon">
            @include('partials.lsts-ai-icon', ['name' => match ($card['icon']) {
              'AW' => 'chat', 'PL' => 'book', 'AT' => 'agents', 'SH' => 'users',
              'SU' => 'support', 'PG' => 'policy', 'MU' => 'usage', default => 'file',
            }])
          </div>
          <h3 id="home-card-{{ $card['icon'] }}">{{ $card['title'] }}</h3>
          <p>{{ $card['description'] }}</p>
          @if(!empty($card['strip']))
          <div class="strip">
            @foreach($card['strip'] as $tag)
              <span>{{ $tag }}</span>
            @endforeach
          </div>
          @endif
          <span class="cta">{{ $card['ctaLabel'] }} <span class="arrow" aria-hidden="true">→</span></span>
        </a>
        @endforeach
      </div>
    </div>
  </section>

  <section id="guidance">
    <div class="wrap">
      <div class="section-head">
        <h2>Guidance & Account</h2>
      </div>
      <div class="grid cols-3 guidance-cards">
        @foreach($guidanceCards as $card)
        @if(empty($card['resources']))
        <a class="card" href="{{ $card['url'] }}" aria-labelledby="home-card-{{ $card['icon'] }}">
        @else
        <div class="card guide-card" aria-labelledby="home-card-{{ $card['icon'] }}">
        @endif
          <div class="icon">
            @include('partials.lsts-ai-icon', ['name' => match ($card['icon']) {
              'AW' => 'chat', 'PL' => 'book', 'AT' => 'agents', 'SH' => 'users',
              'SU' => 'support', 'PG' => 'policy', 'MU' => 'usage', 'GD' => 'book', default => 'file',
            }])
          </div>
          <h3 id="home-card-{{ $card['icon'] }}">{{ $card['title'] }}</h3>
          <p>{{ $card['description'] }}</p>
          @if(!empty($card['resources']))
          <div class="guide-resource-links">
            @foreach($card['resources'] as $resource)
            <a class="cta guide-resource-link" href="{{ route('ai-plus.guides.download', $resource['slug']) }}" target="_blank" rel="noopener">
              {{ $resource['label'] }} <span class="arrow" aria-hidden="true">→</span>
            </a>
            @endforeach
          </div>
          @else
          <span class="cta">{{ $card['ctaLabel'] }} <span class="arrow" aria-hidden="true">→</span></span>
          @endif
        @if(empty($card['resources']))
        </a>
        @else
        </div>
        @endif
        @endforeach
      </div>
    </div>
  </section>

  @if($guideEnabled)
  <aside class="ai-guide" aria-label="LSTS AI+ Guide">
    <section class="ai-guide-panel" id="aiGuidePanel" hidden>
      <div class="ai-guide-head">
        <div class="ai-guide-title">
          <img src="{{ asset('images/ai-plus-guide-bot.png') }}" alt="" class="ai-guide-avatar ai-guide-bot-image" data-guide-bot data-theme-src-mint="{{ asset('images/ai-plus-guide-bot.png') }}" data-theme-src-teal="{{ asset('images/ai-plus-guide-bot.png') }}" data-theme-src-orange="{{ asset('images/ai-plus-guide-bot-orange.png') }}" data-theme-src-burgundy="{{ asset('images/ai-plus-guide-bot-burgundy.png') }}">
          <div>
          <strong>LSTS AI+ Guide</strong>
          <span>Find the right place to start</span>
          </div>
        </div>
        <button type="button" class="ai-guide-close" id="aiGuideClose" aria-label="Close LSTS AI+ Guide">×</button>
      </div>
      <div class="ai-guide-messages" id="aiGuideMessages" aria-live="polite">
        <div class="ai-guide-message assistant">Hi! I can help you find the right place in LSTS AI+. What would you like to do?</div>
      </div>
      @auth
      <form class="ai-guide-form" id="aiGuideForm">
        <label class="sr-only" for="aiGuideInput">Ask LSTS AI+ Guide</label>
        <textarea id="aiGuideInput" rows="2" maxlength="800" placeholder="For example: I want to create an agent…" required></textarea>
        <button type="submit" id="aiGuideSend">Send</button>
      </form>
      @else
      <a class="ai-guide-login" href="{{ route('login.local.form') }}">Sign in to ask the guide →</a>
      @endauth
    </section>
    <button type="button" class="ai-guide-trigger" id="aiGuideTrigger" aria-label="Ask LSTS AI+ Guide" aria-expanded="false" aria-controls="aiGuidePanel">
      <img src="{{ asset('images/ai-plus-guide-bot.png') }}" alt="" class="ai-guide-bot-image" data-guide-bot data-theme-src-mint="{{ asset('images/ai-plus-guide-bot.png') }}" data-theme-src-teal="{{ asset('images/ai-plus-guide-bot.png') }}" data-theme-src-orange="{{ asset('images/ai-plus-guide-bot-orange.png') }}" data-theme-src-burgundy="{{ asset('images/ai-plus-guide-bot-burgundy.png') }}">
    </button>
  </aside>
  @endif

@endsection

@push('styles')
<style>
  .ai-guide{position:fixed;right:20px;bottom:76px;z-index:80;font-family:inherit;}
  .ai-guide-trigger{width:78px;height:78px;border:0;border-radius:50%;background:#f4fbf9;padding:3px;box-shadow:0 12px 30px rgba(22,59,52,.28);cursor:pointer;overflow:hidden;transition:transform .16s,box-shadow .16s;}
  .ai-guide-trigger:hover{transform:translateY(-3px) scale(1.04);box-shadow:0 16px 34px rgba(22,59,52,.34);}.ai-guide-trigger img{width:100%;height:100%;object-fit:contain;display:block;}
  .ai-guide-panel{width:min(360px,calc(100vw - 32px));margin-bottom:10px;background:#fff;border:1px solid #d9e8e3;border-radius:16px;box-shadow:0 18px 50px rgba(22,59,52,.22);overflow:hidden;}
  .ai-guide-head{display:flex;align-items:flex-start;justify-content:space-between;gap:12px;padding:15px 16px;background:#163b34;color:#fff;}
  .ai-guide-title{display:flex;align-items:center;gap:9px;}.ai-guide-avatar{width:35px;height:35px;object-fit:contain;}.ai-guide-head strong,.ai-guide-head span{display:block;}.ai-guide-head span{font-size:14px;color:#cce3de;margin-top:2px;}
  .ai-guide-close{border:0;background:transparent;color:#fff;font-size:25px;line-height:1;cursor:pointer;}
  .ai-guide-messages{max-height:310px;overflow-y:auto;padding:14px;background:#f4fbf9;display:flex;flex-direction:column;gap:10px;}
  .ai-guide-message{max-width:90%;padding:10px 12px;border-radius:12px;font-size:15px;line-height:1.45;white-space:pre-wrap;}
  .ai-guide-message.assistant{align-self:flex-start;background:#fff;color:#1b2e2a;border:1px solid #d9e8e3;}.ai-guide-message.user{align-self:flex-end;background:#1f5147;color:#fff;}.ai-guide-message.error{color:#9d2e23;}
  .ai-guide-form{display:flex;gap:8px;padding:12px;border-top:1px solid #d9e8e3;}.ai-guide-form textarea{flex:1;resize:none;border:1px solid #c6d9d3;border-radius:9px;padding:8px;font:15px inherit;color:#1b2e2a;background:#fff;}.ai-guide-form textarea::placeholder{color:#657772;opacity:1;}.ai-guide-form button{border:0;border-radius:9px;background:#d89b34;color:#1b2e2a;padding:0 12px;font:600 15px inherit;cursor:pointer;}.ai-guide-form button:disabled{opacity:.6;cursor:wait;}
  .ai-guide-login{display:block;padding:15px 16px;color:#1f5147;font-size:15px;font-weight:600;text-decoration:none;}.sr-only{position:absolute;width:1px;height:1px;padding:0;margin:-1px;overflow:hidden;clip:rect(0,0,0,0);white-space:nowrap;border:0;}
  body:has(.ai-guide) .theme-switcher{left:20px;right:auto;}
  @media (max-width:640px){.ai-guide{right:12px;bottom:60px;}.ai-guide-panel{width:calc(100vw - 24px);}body:has(.ai-guide) .theme-switcher{left:12px;right:auto;}}
</style>
@endpush

@if($guideEnabled)
@push('scripts')
<script>
document.addEventListener('DOMContentLoaded', () => {
  const botThemeSources = ['mint', 'teal', 'orange', 'burgundy'];
  const updateGuideBotTheme = (theme) => {
    const activeTheme = botThemeSources.includes(theme) ? theme : 'mint';
    document.querySelectorAll('[data-guide-bot]').forEach((image) => {
      const source = image.dataset[`themeSrc${activeTheme[0].toUpperCase()}${activeTheme.slice(1)}`];
      if (source && image.src !== source) image.src = source;
    });
  };
  updateGuideBotTheme(document.documentElement.dataset.theme || 'mint');
  document.querySelectorAll('#themeSwitcher .theme-swatch').forEach((button) => {
    button.addEventListener('click', () => updateGuideBotTheme(button.dataset.themeValue));
  });

  const panel = document.getElementById('aiGuidePanel');
  const trigger = document.getElementById('aiGuideTrigger');
  const close = document.getElementById('aiGuideClose');
  const form = document.getElementById('aiGuideForm');
  const input = document.getElementById('aiGuideInput');
  const messages = document.getElementById('aiGuideMessages');
  const history = [];

  const setOpen = (open) => {
    panel.hidden = !open;
    trigger.setAttribute('aria-expanded', String(open));
    if (open && input) input.focus();
  };
  trigger.addEventListener('click', () => setOpen(panel.hidden));
  if (close) close.addEventListener('click', () => setOpen(false));

  if (!form) return;
  const append = (role, text, extraClass = '') => {
    const node = document.createElement('div');
    node.className = `ai-guide-message ${role} ${extraClass}`;
    node.textContent = text;
    messages.appendChild(node);
    messages.scrollTop = messages.scrollHeight;
    return node;
  };

  form.addEventListener('submit', async (event) => {
    event.preventDefault();
    const message = input.value.trim();
    if (!message) return;

    append('user', message);
    input.value = '';
    const send = document.getElementById('aiGuideSend');
    send.disabled = true;
    const pending = append('assistant', 'Finding the most relevant guidance…');

    try {
      const response = await fetch('{{ route('ai-plus.guide.reply') }}', {
        method: 'POST',
        headers: {'Content-Type': 'application/json', 'Accept': 'application/json', 'X-CSRF-TOKEN': document.querySelector('meta[name="csrf-token"]').content},
        body: JSON.stringify({message, history}),
      });
      const payload = await response.json();
      if (!response.ok) throw new Error(payload.error || 'We could not get a response. Please try again.');
      pending.textContent = payload.reply;
      history.push({role: 'user', content: message}, {role: 'assistant', content: payload.reply});
      if (history.length > 8) history.splice(0, history.length - 8);
    } catch (error) {
      pending.textContent = error.message || 'Something went wrong. Please try again.';
      pending.classList.add('error');
    } finally {
      send.disabled = false;
      input.focus();
    }
  });
});
</script>
@endpush
@endif
