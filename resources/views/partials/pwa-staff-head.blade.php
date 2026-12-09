{{-- PWA dashboard: dipasang di ponsel sebagai aplikasi "Buruan SAE Petugas" yang langsung membuka /admin. --}}
<link rel="manifest" href="{{ route('manifest.staff') }}">
<meta name="theme-color" content="#0a2918">
<meta name="mobile-web-app-capable" content="yes">
<meta name="apple-mobile-web-app-title" content="SAE Petugas">
<link rel="apple-touch-icon" href="{{ asset('images/brand/petugas-icon-180.png') }}">
<meta name="service-worker" content="{{ asset('sw.js') }}">
