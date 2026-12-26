# Khởi chạy nhanh Python Engine trên máy dev Windows (127.0.0.1:8001)
$ErrorActionPreference = "Stop"

$EngineDir = Split-Path -Parent $MyInvocation.MyCommand.Path
$VenvPython = Join-Path $EngineDir ".venv\Scripts\python.exe"

if (-not (Test-Path $VenvPython)) {
    Write-Error "Chưa có môi trường ảo .venv. Hãy chạy: uv venv .venv && uv pip install -r requirements.txt"
}

$HostAddr = if ($env:PYTHON_ENGINE_HOST) { $env:PYTHON_ENGINE_HOST } elseif ($env:IMPOSITION_ENGINE_HOST) { $env:IMPOSITION_ENGINE_HOST } else { "127.0.0.1" }
$Port = if ($env:PYTHON_ENGINE_PORT) { $env:PYTHON_ENGINE_PORT } elseif ($env:IMPOSITION_ENGINE_PORT) { $env:IMPOSITION_ENGINE_PORT } else { "8001" }

Write-Host "Starting Malibu Print Python Engine on http://${HostAddr}:${Port} ..." -ForegroundColor Cyan
Push-Location $EngineDir
try {
    & $VenvPython -m uvicorn app.main:app --host $HostAddr --port $Port --reload
} finally {
    Pop-Location
}
