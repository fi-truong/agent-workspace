<meta name="gallery-vote-url" content="{{ route('ai-plus.sharing-showcase.gallery.votes', absolute: false) }}">
<meta name="csrf-token" content="{{ csrf_token() }}">
<link rel="stylesheet" href="{{ asset('css/showcase-gallery-voting.css') }}">
<script nonce="{{ $nonce }}" src="{{ asset('js/showcase-gallery-voting.js') }}" defer></script>
