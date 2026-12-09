@php
    $defaultMeta = [
        'title'       => 'BLESSLUXE — Luxury Atelier',
        'description' => 'Curated luxury women\'s fashion. Drops, group buys and Bees loyalty.',
        'image'       => rtrim(config('app.url', url('/')), '/') . '/logo.png',
        'canonical'   => url()->current(),
        'type'        => 'website',
        'json_ld'     => null,
    ];
    $meta = array_merge($defaultMeta, $meta ?? []);
@endphp
<!DOCTYPE html>
<html lang="{{ str_replace('_', '-', app()->getLocale()) }}">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <meta name="csrf-token" content="{{ csrf_token() }}">
    {{-- Google Analytics: only the id travels here. Nothing from Google loads until the visitor says OK (analytics.js). --}}
    @if (config('services.google_tag.id'))
        <meta name="google-tag" content="{{ config('services.google_tag.id') }}">
    @endif
    <link rel="icon" href="/icon.png">
    {{-- Bless Hive installs as an app ("Add to Home Screen"). --}}
    <link rel="manifest" href="/hive.webmanifest">
    <meta name="theme-color" content="#FDF8F3">
    <link rel="apple-touch-icon" href="/hive-icon-192.png">
    <meta name="apple-mobile-web-app-capable" content="yes">
    <meta name="apple-mobile-web-app-title" content="Bless Hive">
    <title>{{ $meta['title'] }}</title>
    <meta name="description" content="{{ $meta['description'] }}">
    <link rel="canonical" href="{{ $meta['canonical'] }}">

    {{-- Open Graph (Facebook, LinkedIn, WhatsApp, etc.) --}}
    <meta property="og:site_name" content="BLESSLUXE">
    <meta property="og:type" content="{{ $meta['type'] }}">
    <meta property="og:title" content="{{ $meta['title'] }}">
    <meta property="og:description" content="{{ $meta['description'] }}">
    <meta property="og:image" content="{{ $meta['image'] }}">
    <meta property="og:image:alt" content="{{ $meta['title'] }}">
    @if (! empty($meta['image_size']))
        <meta property="og:image:width" content="{{ $meta['image_size'][0] }}">
        <meta property="og:image:height" content="{{ $meta['image_size'][1] }}">
    @endif
    <meta property="og:url" content="{{ $meta['canonical'] }}">

    {{-- Twitter / X cards --}}
    <meta name="twitter:card" content="summary_large_image">
    <meta name="twitter:title" content="{{ $meta['title'] }}">
    <meta name="twitter:description" content="{{ $meta['description'] }}">
    <meta name="twitter:image" content="{{ $meta['image'] }}">

    @if (! empty($meta['json_ld']))
        <script type="application/ld+json">{!! json_encode(array_filter($meta['json_ld'], fn ($v) => $v !== null), JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE) !!}</script>
    @endif

    @vite(['resources/css/app.css', 'resources/js/store.js'])
</head>
<body class="font-body antialiased bg-cream text-black">
    <div id="store-app"></div>
</body>
</html>
