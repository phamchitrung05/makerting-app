<!DOCTYPE html>
<html lang="vi">
<head>
  <meta charset="UTF-8" />
  <link rel="icon" type="image/x-icon" href="{{ asset('favicon.ico') }}?v=3" />
  <link rel="icon" type="image/png" sizes="64x64" href="{{ asset('favicon-64.png') }}?v=3" />
  <meta name="robots" content="noindex, nofollow" />
  <meta name="viewport" content="width=device-width, initial-scale=1.0" />
  <title>Xem thử màn hình Loading — Malibu Print</title>
  <link rel="stylesheet" type="text/css" href="{{ asset('loader.css') }}?v=2" />
  <style>
    .preview-controls {
      position: fixed;
      inset-block-end: 16px;
      inset-inline-end: 16px;
      z-index: 100;
      display: flex;
      gap: 8px;
    }

    .preview-btn {
      padding: 8px 14px;
      border: 1px solid rgba(115, 103, 240, 0.35);
      border-radius: 8px;
      background: rgba(255, 255, 255, 0.92);
      color: #2f2b3d;
      font-family: system-ui, sans-serif;
      font-size: 13px;
      font-weight: 600;
      cursor: pointer;
    }

    .preview-btn.active {
      background: #7367f0;
      color: #fff;
      border-color: #7367f0;
    }
  </style>
</head>
<body>
  <div id="loading-bg">
    <div class="loading-logo">
      <img
        src="{{ asset('images/loading-logo.png') }}"
        alt="Malibu Print"
      />
    </div>
    <div class="loading">
      <div class="effect-1 effects"></div>
      <div class="effect-2 effects"></div>
      <div class="effect-3 effects"></div>
    </div>
  </div>

  <div class="preview-controls">
    <button id="btn-light" type="button" class="preview-btn" onclick="setTheme('light')">Nền sáng</button>
    <button id="btn-dark" type="button" class="preview-btn" onclick="setTheme('dark')">Nền tối</button>
  </div>

  <script>
    function setTheme(mode) {
      const isDark = mode === 'dark'
      document.documentElement.style.setProperty('--initial-loader-bg', isDark ? '#25293C' : '#FFFFFF')
      document.documentElement.style.setProperty('--initial-loader-color', '#7367F0')
      document.getElementById('btn-light').classList.toggle('active', !isDark)
      document.getElementById('btn-dark').classList.toggle('active', isDark)
    }

    const params = new URLSearchParams(window.location.search)
    setTheme(params.get('theme') === 'dark' ? 'dark' : 'light')
  </script>
</body>
</html>
