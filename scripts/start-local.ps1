$ErrorActionPreference = 'Stop'

$projectRoot = (Resolve-Path (Join-Path $PSScriptRoot '..')).Path
$runtimeRoot = Join-Path $projectRoot '.runtime'
$postgresRoot = Join-Path $runtimeRoot 'postgres'
$postgresBin = Join-Path $postgresRoot 'install\pgsql\bin'
$postgresData = Join-Path $postgresRoot 'data'
$postgresLog = Join-Path $postgresRoot 'server.log'
$phpPath = Join-Path $runtimeRoot 'php\php.exe'
$pythonPath = Join-Path $projectRoot '.venv\Scripts\python.exe'
$semanticPath = Join-Path $projectRoot 'ai_service\server.py'
$ocrScript = Join-Path $PSScriptRoot 'ocr_pending.php'
$tesseractPath = Join-Path $runtimeRoot 'ocr\tesseract\tesseract.exe'
$tessdataPath = Join-Path $runtimeRoot 'ocr\tesseract\tessdata'
$phpPidPath = Join-Path $runtimeRoot 'php-server.pid'
$semanticPidPath = Join-Path $runtimeRoot 'semantic-server.pid'
$ocrPidPath = Join-Path $runtimeRoot 'ocr-worker.pid'
$ocrStopPath = Join-Path $runtimeRoot 'ocr-worker.stop'
$stdoutPath = Join-Path $runtimeRoot 'php-server.stdout.log'
$stderrPath = Join-Path $runtimeRoot 'php-server.stderr.log'
$semanticStdoutPath = Join-Path $runtimeRoot 'semantic-server.stdout.log'
$semanticStderrPath = Join-Path $runtimeRoot 'semantic-server.stderr.log'
$ocrStdoutPath = Join-Path $runtimeRoot 'ocr-worker.stdout.log'
$ocrStderrPath = Join-Path $runtimeRoot 'ocr-worker.stderr.log'

# Give the bundled PHP/OpenSSL runtime the Windows trusted root certificates
# so outbound SMTP over TLS can validate the relay certificate.
$caBundlePath = Join-Path $runtimeRoot 'php\extras\ssl\windows-ca-bundle.pem'
$caBundleDirectory = Split-Path -Parent $caBundlePath
if (-not (Test-Path -LiteralPath $caBundleDirectory)) {
    New-Item -ItemType Directory -Path $caBundleDirectory -Force | Out-Null
}
$rootCertificates = @(
    Get-ChildItem -Path 'Cert:\LocalMachine\Root', 'Cert:\CurrentUser\Root' -ErrorAction SilentlyContinue |
        Sort-Object Thumbprint -Unique
)
if (-not $rootCertificates.Count) {
    throw 'Windows trusted root certificates could not be read; secure SMTP certificate validation is unavailable.'
}
$certificatePem = foreach ($certificate in $rootCertificates) {
    '-----BEGIN CERTIFICATE-----'
    [Convert]::ToBase64String($certificate.RawData, [Base64FormattingOptions]::InsertLineBreaks)
    '-----END CERTIFICATE-----'
    ''
}
[System.IO.File]::WriteAllLines($caBundlePath, [string[]] $certificatePem, [System.Text.Encoding]::ASCII)
$env:SRAMS_SMTP_CA_FILE = $caBundlePath

foreach ($requiredPath in @(
    (Join-Path $postgresBin 'postgres.exe'),
    (Join-Path $postgresBin 'pg_ctl.exe'),
    $postgresData,
    $phpPath,
    (Join-Path $runtimeRoot 'php\php.ini'),
    $pythonPath,
    $semanticPath,
    $ocrScript,
    $tesseractPath,
    (Join-Path $tessdataPath 'eng.traineddata')
)) {
    if (-not (Test-Path $requiredPath)) {
        throw "Local runtime is incomplete: $requiredPath"
    }
}

$env:PATH = "$postgresBin;$env:PATH"
$phpModules = & $phpPath -m
if ($LASTEXITCODE -ne 0 -or $phpModules -notcontains 'PDO' -or $phpModules -notcontains 'pdo_pgsql') {
    throw 'PHP PostgreSQL support is not enabled. Check .runtime/php/php.ini.'
}

& (Join-Path $postgresBin 'pg_isready.exe') -h 127.0.0.1 -p 15432 *> $null
if ($LASTEXITCODE -ne 0) {
    & (Join-Path $postgresBin 'pg_ctl.exe') -D $postgresData -l $postgresLog -o '-h 127.0.0.1 -p 15432' start
    if ($LASTEXITCODE -ne 0) {
        throw "PostgreSQL failed to start. See $postgresLog"
    }
}

$env:HF_HOME = Join-Path $runtimeRoot 'huggingface'
$env:SRAMS_TESSERACT_PATH = $tesseractPath
$env:TESSDATA_PREFIX = $tessdataPath
$env:SRAMS_OCR_PYTHON = $pythonPath
$env:SRAMS_OCR_STOP_FILE = $ocrStopPath
$env:SRAMS_OCR_LANGUAGE = 'eng+fil'
$env:PATH = "$(Split-Path $tesseractPath);$env:PATH"
& $pythonPath -c 'import pymupdf'
if ($LASTEXITCODE -ne 0) {
    throw 'The OCR PDF renderer is missing. Install ocr_service/requirements.txt in .venv.'
}

$tesseractLanguages = & $tesseractPath --list-langs 2>$null
if ($LASTEXITCODE -ne 0 -or $tesseractLanguages -notcontains 'eng' -or $tesseractLanguages -notcontains 'fil') {
    throw 'Tesseract English and Filipino recognition data are required.'
}

if (Test-Path $ocrStopPath) {
    Remove-Item -LiteralPath $ocrStopPath -Force
}
$existingOcrPid = 0
if (Test-Path $ocrPidPath) {
    [void][int]::TryParse((Get-Content $ocrPidPath -Raw).Trim(), [ref]$existingOcrPid)
}
$existingOcrWorker = if ($existingOcrPid -gt 0) { Get-CimInstance Win32_Process -Filter "ProcessId = $existingOcrPid" -ErrorAction SilentlyContinue }
if (-not ($existingOcrWorker -and $existingOcrWorker.ExecutablePath -eq $phpPath -and $existingOcrWorker.CommandLine -match 'ocr_pending\.php.*--watch')) {
    $ocrWorker = Start-Process -FilePath $phpPath `
        -ArgumentList @($ocrScript, '--watch') `
        -WorkingDirectory $projectRoot `
        -WindowStyle Hidden `
        -RedirectStandardOutput $ocrStdoutPath `
        -RedirectStandardError $ocrStderrPath `
        -PassThru
    Set-Content -LiteralPath $ocrPidPath -Value $ocrWorker.Id -NoNewline
}

$semanticHealthy = $false
try {
    $health = Invoke-RestMethod -Uri 'http://127.0.0.1:8000/health' -TimeoutSec 2
    $semanticHealthy = $health.ok -eq $true
} catch {
    $semanticHealthy = $false
}

if (-not $semanticHealthy) {
    $semanticServer = Start-Process -FilePath $pythonPath `
        -ArgumentList @($semanticPath) `
        -WorkingDirectory $projectRoot `
        -WindowStyle Hidden `
        -RedirectStandardOutput $semanticStdoutPath `
        -RedirectStandardError $semanticStderrPath `
        -PassThru
    Set-Content -LiteralPath $semanticPidPath -Value $semanticServer.Id -NoNewline
}

if (Test-Path $phpPidPath) {
    $previousPid = 0
    [void][int]::TryParse((Get-Content $phpPidPath -Raw).Trim(), [ref]$previousPid)
    $previousServer = if ($previousPid -gt 0) { Get-CimInstance Win32_Process -Filter "ProcessId = $previousPid" -ErrorAction SilentlyContinue }
    if ($previousServer -and $previousServer.ExecutablePath -eq $phpPath -and $previousServer.CommandLine -match '127\.0\.0\.1:8080') {
        Write-Output 'SRAMS is already running at http://127.0.0.1:8080/'
        exit 0
    }
    Remove-Item -LiteralPath $phpPidPath -Force
}

$webServer = Start-Process -FilePath $phpPath `
    -ArgumentList @('-S', '127.0.0.1:8080', '-t', $projectRoot, (Join-Path $PSScriptRoot 'router.php')) `
    -WorkingDirectory $projectRoot `
    -WindowStyle Hidden `
    -RedirectStandardOutput $stdoutPath `
    -RedirectStandardError $stderrPath `
    -PassThru

Set-Content -LiteralPath $phpPidPath -Value $webServer.Id -NoNewline
Write-Output 'SRAMS is running at http://127.0.0.1:8080/'
