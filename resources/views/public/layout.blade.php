@php
  $seoFallback = [
    'title'       => trim($__env->yieldContent('title', '')),
    'description' => trim($__env->yieldContent('meta_description', '')),
    'keywords'    => trim($__env->yieldContent('meta_keywords', '')),
    'og_image'    => trim($__env->yieldContent('og_image', '')),
  ];
  $seo = \Modules\Seo\Settings\SeoSettings::safeSeoForPath(request()->getPathInfo(), $seoFallback);
@endphp
<!DOCTYPE html>
<html lang="vi">
<head>
  <meta charset="UTF-8" />
  <meta name="viewport" content="width=device-width, initial-scale=1.0" />
  <meta name="robots" content="{{ $seo['robots'] }}" />
  <link rel="canonical" href="{{ $seo['canonical'] }}" />
  <link rel="icon" type="image/x-icon" href="{{ asset('favicon.ico') }}?v=3" />
  <link rel="icon" type="image/png" sizes="64x64" href="{{ asset('favicon-64.png') }}?v=3" />
  <link rel="apple-touch-icon" sizes="180x180" href="{{ asset('apple-touch-icon.png') }}?v=3" />
  <title>{{ $seo['title'] }}</title>
  @if ($seo['description'] !== '')
    <meta name="description" content="{{ $seo['description'] }}" />
  @endif
  @if ($seo['keywords'] !== '')
    <meta name="keywords" content="{{ $seo['keywords'] }}" />
  @endif
  <meta property="og:site_name" content="{{ $seo['site_name'] }}" />
  <meta property="og:type" content="{{ $seo['og_type'] }}" />
  <meta property="og:locale" content="{{ $seo['og_locale'] }}" />
  <meta property="og:title" content="{{ $seo['title'] }}" />
  <meta property="og:url" content="{{ $seo['canonical'] }}" />
  @if ($seo['description'] !== '')
    <meta property="og:description" content="{{ $seo['description'] }}" />
  @endif
  @if ($seo['og_image'] !== '')
    <meta property="og:image" content="{{ $seo['og_image'] }}" />
  @endif
  <meta name="twitter:card" content="{{ $seo['twitter_card'] }}" />
  <meta name="twitter:title" content="{{ $seo['title'] }}" />
  @if ($seo['description'] !== '')
    <meta name="twitter:description" content="{{ $seo['description'] }}" />
  @endif
  @if ($seo['og_image'] !== '')
    <meta name="twitter:image" content="{{ $seo['og_image'] }}" />
  @endif
  @if ($seo['twitter_site'] !== '')
    <meta name="twitter:site" content="{{ $seo['twitter_site'] }}" />
  @endif
  @foreach (\Modules\Settings\Settings\GeneralSettings::safeHeadMetaTags() as $metaTag)
    <meta {{ $metaTag['attr'] }}="{{ $metaTag['name'] }}" content="{{ $metaTag['content'] }}" />
  @endforeach
  @if (! empty($seo['schema_json']))
    <script type="application/ld+json">{!! $seo['schema_json'] !!}</script>
  @endif
  @stack('head')
  <style>
    *, *::before, *::after { box-sizing: border-box; }
    html, body {
      margin: 0;
      padding: 0;
      min-height: 100%;
      font-family: -apple-system, BlinkMacSystemFont, "Segoe UI", Roboto, "Helvetica Neue", Arial, sans-serif;
      color: #1f2937;
      background-color: #f8fafc;
      line-height: 1.6;
    }
  </style>
  @stack('styles')
</head>
<body>
  @yield('content')
  @stack('scripts')
</body>
</html>
