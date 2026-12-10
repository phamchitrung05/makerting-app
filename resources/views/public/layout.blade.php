<!DOCTYPE html>
<html lang="vi">
<head>
  <meta charset="UTF-8" />
  <meta name="viewport" content="width=device-width, initial-scale=1.0" />
  <meta name="robots" content="index, follow" />
  <link rel="icon" href="{{ asset('favicon.ico') }}" />
  <title>@yield('title', config('app.name', 'Malibu Print'))</title>
  @hasSection('meta_description')
    <meta name="description" content="@yield('meta_description')" />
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
