<#
 Builds the MensaOS POS Windows installer (an .exe) on a Windows PC that has Laragon (or any PHP 8.3 NTS x64), Composer and Node.js 20+.
 Your project is not touched: it is copied to C:\mensaos-build and built there.

   powershell -ExecutionPolicy Bypass -File build-windows.ps1
   options:  -Php C:\path\to\php-8.3-folder   -SkipTests   -UpdateUrl https://updates.example.com/pos   -Out C:\somewhere
#>
param([string]$Php = '', [switch]$SkipTests, [string]$UpdateUrl = '', [string]$Out = "$env:USERPROFILE\Desktop")
$ErrorActionPreference = 'Stop'
function Step($m) { Write-Host "`n== $m" -ForegroundColor Cyan }
function Run($exe, $argv, $cwd) { Push-Location $cwd; try { & $exe @argv; if ($LASTEXITCODE -ne 0) { throw "$exe $($argv -join ' ') failed ($LASTEXITCODE)" } } finally { Pop-Location } }

$project = (Resolve-Path (Join-Path $PSScriptRoot '..')).Path
$work = 'C:\mensaos-build'
Step 'Looking for PHP 8.3 (Non Thread Safe, x64)'
$phpDir = $Php
if (-not $phpDir) {
  $cands = @(Get-ChildItem 'C:\laragon\bin\php' -Directory -ErrorAction SilentlyContinue | Where-Object Name -like 'php-8.3*' | Sort-Object Name -Descending)
  if ($cands.Count) { $phpDir = $cands[0].FullName } else { $c = Get-Command php -ErrorAction SilentlyContinue; if ($c) { $phpDir = Split-Path $c.Source } }
}
if (-not $phpDir -or -not (Test-Path "$phpDir\php.exe")) { throw 'PHP not found. Pass -Php C:\path\to\php-8.3 (the folder that holds php.exe and ext\).' }
$v = & "$phpDir\php.exe" -v | Out-String
if ($v -notmatch 'PHP 8\.3') { throw "Need PHP 8.3, found: $($v.Split("`n")[0])" }
if ($v -notmatch 'NTS') { throw 'Need the Non Thread Safe (NTS) PHP build.' }
Write-Host "Using $phpDir"
if (-not (Get-Command composer -ErrorAction SilentlyContinue)) { throw 'Composer not found on PATH.' }
if (-not (Get-Command npm -ErrorAction SilentlyContinue)) { throw 'Node.js / npm not found on PATH.' }

Step 'Copying the project to a clean build folder'
if (Test-Path $work) { Remove-Item $work -Recurse -Force }
New-Item -ItemType Directory $work | Out-Null
$app = "$work\pos"
robocopy $project $app /E /XD vendor node_modules .git storage dist resources\php resources\app /XF .env *.sqlite *.log /NFL /NDL /NJH /NJS /NP | Out-Null
if ($LASTEXITCODE -ge 8) { throw 'Copy failed.' }
foreach ($d in 'storage\app', 'storage\framework\cache\data', 'storage\framework\sessions', 'storage\framework\views', 'storage\logs', 'bootstrap\cache') { New-Item -ItemType Directory -Force "$app\$d" | Out-Null }

Step 'Installing PHP packages (production only)'
$env:COMPOSER_ALLOW_SUPERUSER = '1'
Run 'composer' @('install', '--no-dev', '--optimize-autoloader', '--no-interaction', '--prefer-dist') $app

Step 'Bundling PHP'
$res = "$app\electron\resources"
New-Item -ItemType Directory -Force "$res\php" | Out-Null
Copy-Item "$phpDir\*" "$res\php" -Recurse -Force -Exclude '*.pdb', 'php.ini', 'php.ini-*'
$ext = 'curl', 'fileinfo', 'gd', 'mbstring', 'openssl', 'pdo_sqlite', 'sqlite3', 'zip', 'intl' | Where-Object { Test-Path "$res\php\ext\php_$_.dll" }
$ini = @('; MensaOS POS bundled PHP', 'extension_dir=ext', 'memory_limit=512M', 'date.timezone=UTC', 'display_errors=Off', 'log_errors=On', 'opcache.enable_cli=0') + ($ext | ForEach-Object { "extension=$_" })
Set-Content "$res\php\php.ini" $ini -Encoding ASCII
foreach ($ca in 'C:\laragon\etc\ssl\cacert.pem', "$phpDir\extras\ssl\cacert.pem", "$phpDir\cacert.pem") { if (Test-Path $ca) { Copy-Item $ca "$res\php\cacert.pem" -Force; break } }
if (-not (Test-Path "$res\php\cacert.pem")) { Write-Warning 'No cacert.pem found: HTTPS calls to the Back Office may fail until one is placed in resources\php.' }
$missing = 'pdo_sqlite', 'sqlite3', 'mbstring', 'openssl', 'curl', 'fileinfo', 'gd' | Where-Object { $ext -notcontains $_ }
if ($missing) { throw "This PHP lacks required extensions: $($missing -join ', ')" }

Step 'Checking the bundled PHP can start the POS'
$check = & "$res\php\php.exe" -c "$res\php\php.ini" -d "extension_dir=$res\php\ext" -r "foreach(['pdo_sqlite','sqlite3','mbstring','openssl','curl','fileinfo','gd'] as `$e){ if(!extension_loaded(`$e)){echo 'missing '.`$e; exit(1);} } echo 'ok';"
if ($check -ne 'ok') { throw "Bundled PHP check failed: $check" }

Step 'Installing desktop packages'
$el = "$app\electron"
Run 'npm' @('install', '--no-audit', '--no-fund') $el
if (-not $SkipTests) { Step 'Running the desktop tests'; Run 'npm' @('test') $el }

Step 'Building the installer (this takes a few minutes)'
$env:POS_UPDATE_URL = if ($UpdateUrl) { $UpdateUrl } elseif ($env:POS_UPDATE_URL) { $env:POS_UPDATE_URL } else { 'https://updates.mensaos.invalid/pos' }
$env:CSC_IDENTITY_AUTO_DISCOVERY = 'false'
Run 'npm' @('run', 'dist') $el

$exe = Get-ChildItem "$el\dist\*.exe" | Where-Object Name -notlike '*uninstaller*' | Sort-Object LastWriteTime -Descending | Select-Object -First 1
if (-not $exe) { throw 'The build finished but no .exe was produced.' }
New-Item -ItemType Directory -Force $Out | Out-Null
Copy-Item $exe.FullName $Out -Force
Step "Done: $Out\$($exe.Name)"
if (-not ($env:WIN_CSC_LINK)) { Write-Host 'The installer is not code-signed, so Windows SmartScreen will warn on first run ("More info" > "Run anyway").' -ForegroundColor Yellow }
