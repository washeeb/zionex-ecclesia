<#
.SYNOPSIS
  Makes the offline pack: the backup route for installing ZionEX Zoe on Windows when, at the time of the
  installation, there is no internet or the download sites cannot be reached. The usual installation downloads these
  itself; this is the fallback.

  Run it beforehand on any PC that has internet. It downloads PostgreSQL, PHP 8.4 and the Caddy web server, checks
  each against the fingerprint its maker publishes (PostgreSQL publishes none; its fingerprint is recorded here so a
  damaged copy is still caught), and writes offline-pack.json listing every file and its fingerprint. Copy the
  folder, with setup.exe or the release ZIP, to a USB stick. setup.exe uses a folder called offline-pack beside it by
  itself; install.ps1 takes -OfflinePack <folder>. The release ZIP already carries Zoe's PHP libraries.

.EXAMPLE
  powershell -ExecutionPolicy Bypass -File offline-pack.ps1 -Out D:\offline-pack
#>
param(
  [string]$Out = (Join-Path (Get-Location) 'offline-pack'),
  [string]$PgVersion = '17.6-1',     # keep in step with install.ps1
  [string]$CaddyVersion = '2.10.0'   # keep in step with install.ps1
)
$ErrorActionPreference = 'Stop'
[Net.ServicePointManager]::SecurityProtocol = [Net.ServicePointManager]::SecurityProtocol -bor [Net.SecurityProtocolType]::Tls12
$ProgressPreference = 'SilentlyContinue'
function Say($m) { Write-Host "`n==> $m" -ForegroundColor Cyan }
function Die($m) { Write-Host "`nStopped: $m" -ForegroundColor Red; exit 1 }
function Sha($file, $algo = 'SHA256') { (Get-FileHash $file -Algorithm $algo).Hash.ToLower() }
function Fetch($url, $file) {
  if (Test-Path $file) { return }
  try { Invoke-WebRequest $url -OutFile "$file.part"; Move-Item "$file.part" $file -Force }
  catch { Remove-Item "$file.part" -Force -ErrorAction SilentlyContinue; Die "Could not download $url ($($_.Exception.Message)). This PC needs internet to make the pack." }
}
New-Item -ItemType Directory -Force $Out | Out-Null
$files = @()

Say "1/3 PostgreSQL $PgVersion"
$pg = "postgresql-$PgVersion-binaries.zip"   # the name install.ps1 looks for
Fetch "https://get.enterprisedb.com/postgresql/postgresql-$PgVersion-windows-x64-binaries.zip" "$Out\$pg"
$files += [pscustomobject]@{ file = $pg; sha256 = (Sha "$Out\$pg"); checked = 'recorded here (the maker publishes no fingerprint)' }

Say '2/3 PHP 8.4'
$build = (Invoke-RestMethod 'https://windows.php.net/downloads/releases/releases.json').'8.4'.'nts-vs17-x64'
$php = $build.zip.path
Fetch "https://windows.php.net/downloads/releases/$php" "$Out\$php"
if ((Sha "$Out\$php") -ne $build.zip.sha256.ToLower()) { Remove-Item "$Out\$php"; Die 'The PHP download is damaged (fingerprint differs from windows.php.net). Run again.' }
$files += [pscustomobject]@{ file = $php; sha256 = (Sha "$Out\$php"); checked = 'windows.php.net' }

Say "3/3 Caddy $CaddyVersion"
$caddy = "caddy_$($CaddyVersion)_windows_amd64.zip"; $sums = "caddy_$($CaddyVersion)_checksums.txt"
$base = "https://github.com/caddyserver/caddy/releases/download/v$CaddyVersion"
Fetch "$base/$caddy" "$Out\$caddy"; Fetch "$base/$sums" "$Out\$sums"
$want = ((Get-Content "$Out\$sums" | Where-Object { $_ -match "\s$([regex]::Escape($caddy))$" }) -split '\s+')[0]
if (-not $want -or (Sha "$Out\$caddy" 'SHA512') -ne $want.ToLower()) { Remove-Item "$Out\$caddy", "$Out\$sums"; Die 'The Caddy download is damaged (fingerprint differs). Run again.' }
$files += [pscustomobject]@{ file = $caddy; sha256 = (Sha "$Out\$caddy"); checked = 'caddy checksums (SHA-512)' }
$files += [pscustomobject]@{ file = $sums; sha256 = (Sha "$Out\$sums"); checked = 'recorded here' }

[pscustomobject]@{ made = (Get-Date -Format 'yyyy-MM-dd'); postgresql = $PgVersion; caddy = $CaddyVersion; php = $php; files = $files } |
  ConvertTo-Json -Depth 4 | Set-Content "$Out\offline-pack.json" -Encoding UTF8
Say "Done: $Out ($([math]::Round(((Get-ChildItem $Out | Measure-Object Length -Sum).Sum) / 1MB)) MB). Copy this folder beside setup.exe (named offline-pack) or give install.ps1 -OfflinePack <folder>."
