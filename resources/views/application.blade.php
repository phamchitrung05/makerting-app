<!DOCTYPE html>
<html lang="en">
<head>
  <meta charset="UTF-8" />
  <link rel="icon" type="image/x-icon" href="{{ asset('favicon.ico') }}?v=3" />
  <link rel="icon" type="image/png" sizes="64x64" href="{{ asset('favicon-64.png') }}?v=3" />
  <link rel="apple-touch-icon" sizes="180x180" href="{{ asset('apple-touch-icon.png') }}?v=3" />
  @php
    $adminSeo = \Modules\Seo\Settings\SeoSettings::safeAdminSeo();
  @endphp
  <meta name="robots" content="{{ $adminSeo['robots'] }}" />
  <meta name="viewport" content="width=device-width, initial-scale=1.0" />
  @foreach (\Modules\Settings\Settings\GeneralSettings::safeHeadMetaTags() as $metaTag)
    <meta {{ $metaTag['attr'] }}="{{ $metaTag['name'] }}" content="{{ $metaTag['content'] }}" />
  @endforeach
  <title>{{ $adminSeo['title'] }}</title>
  <link rel="stylesheet" type="text/css" href="{{ asset('loader.css') }}?v=2" />
  @php
    $reverbApp = config('reverb.apps.apps.0', []);
    $reverbClientConfig = [
      'key' => $reverbApp['key'] ?? null,
      'host' => $reverbApp['options']['host'] ?? null,
      'port' => $reverbApp['options']['port'] ?? null,
      'scheme' => $reverbApp['options']['scheme'] ?? null,
    ];
  @endphp
  <script>
    window.__REVERB_CONFIG__ = @json($reverbClientConfig);
    window.__ADMIN_PATH__ = @json(app(\Modules\Settings\Services\AdminPathResolver::class)->current());
  </script>
  @vite(['resources/js/main.js'])
</head>

<body>
  <div id="app">
    <div id="loading-bg">
      <div class="loading-logo">
        <img
          src="{{ asset('images/loading-logo.png') }}"
          alt="Malibu Print"
        />
      </div>
      <div class=" loading">
        <div class="effect-1 effects"></div>
        <div class="effect-2 effects"></div>
        <div class="effect-3 effects"></div>
      </div>
    </div>
  </div>
  
  <script>
    const loaderColor = localStorage.getItem('vuexy-initial-loader-bg') || '#FFFFFF'
    const primaryColor = localStorage.getItem('vuexy-initial-loader-color') || '#7367F0'

    if (loaderColor)
      document.documentElement.style.setProperty('--initial-loader-bg', loaderColor)
    if (loaderColor)
      document.documentElement.style.setProperty('--initial-loader-bg', loaderColor)

    if (primaryColor)
      document.documentElement.style.setProperty('--initial-loader-color', primaryColor)
    </script>
  </body>
</html>
