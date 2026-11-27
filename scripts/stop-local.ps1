$ErrorActionPreference = 'Stop'

$projectRoot = (Resolve-Path (Join-Path $PSScriptRoot '..')).Path
$runtimeRoot = Join-Path $projectRoot '.runtime'
$phpPidPath = Join-Path $runtimeRoot 'php-server.pid'
$semanticPidPath = Join-Path $runtimeRoot 'semantic-server.pid'
$ocrPidPath = Join-Path $runtimeRoot 'ocr-worker.pid'
$ocrStopPath = Join-Path $runtimeRoot 'ocr-worker.stop'
$phpPath = Join-Path $runtimeRoot 'php\php.exe'
$pythonPath = Join-Path $projectRoot '.venv\Scripts\python.exe'
$postgresBin = Join-Path $runtimeRoot 'postgres\install\pgsql\bin'
$postgresData = Join-Path $runtimeRoot 'postgres\data'

foreach ($service in @(
    @{ PidPath = $phpPidPath; Executable = $phpPath; CommandMatch = '127\.0\.0\.1:8080' },
    @{ PidPath = $semanticPidPath; Executable = $pythonPath; CommandMatch = 'ai_service\\server\.py' }
)) {
    if (Test-Path $service.PidPath) {
        $serverPid = 0
        [void][int]::TryParse((Get-Content $service.PidPath -Raw).Trim(), [ref]$serverPid)
        if ($serverPid -gt 0) {
            $serverProcess = Get-CimInstance Win32_Process -Filter "ProcessId = $serverPid" -ErrorAction SilentlyContinue
            if ($serverProcess -and $serverProcess.ExecutablePath -eq $service.Executable -and $serverProcess.CommandLine -match $service.CommandMatch) {
                Stop-Process -Id $serverPid
            }
        }
        Remove-Item -LiteralPath $service.PidPath -Force
    }
}

if (Test-Path $ocrPidPath) {
    $ocrPid = 0
    [void][int]::TryParse((Get-Content $ocrPidPath -Raw).Trim(), [ref]$ocrPid)
    Set-Content -LiteralPath $ocrStopPath -Value 'stop' -NoNewline
    if ($ocrPid -gt 0) {
        try {
            Wait-Process -Id $ocrPid -Timeout 180 -ErrorAction Stop
        } catch {
            if (Get-Process -Id $ocrPid -ErrorAction SilentlyContinue) {
                & taskkill.exe /PID $ocrPid /T /F *> $null
            }
        }
    }
    Remove-Item -LiteralPath $ocrPidPath -Force -ErrorAction SilentlyContinue
    Remove-Item -LiteralPath $ocrStopPath -Force -ErrorAction SilentlyContinue
}

& (Join-Path $postgresBin 'pg_isready.exe') -h 127.0.0.1 -p 15432 *> $null
if ($LASTEXITCODE -eq 0) {
    & (Join-Path $postgresBin 'pg_ctl.exe') -D $postgresData stop -m fast
}
