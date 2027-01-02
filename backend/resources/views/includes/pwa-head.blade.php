{{-- PWA: instalable en el teléfono (manifest + colores + ícono de iOS). El service worker se registra desde inertia.ts. --}}
<link rel="manifest" href="{{ asset('manifest.webmanifest') }}">
<meta name="theme-color" content="#060324">
<meta name="mobile-web-app-capable" content="yes">
<meta name="apple-mobile-web-app-capable" content="yes">
<meta name="apple-mobile-web-app-title" content="PlayRKE">
<meta name="apple-mobile-web-app-status-bar-style" content="black-translucent">
<link rel="apple-touch-icon" href="{{ asset('img/pwa/apple-touch-icon.png') }}">
