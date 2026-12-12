<#
.SYNOPSIS
  Installs ZionEX Zoe on a Windows PC or server, doing what the installation guide describes by hand. Run as
  administrator. Safe to run again: that is how an update is installed (a backup is made first; .env and the
  church's files are kept).

.EXAMPLE
  powershell -ExecutionPolicy Bypass -File install.ps1 -Release C:\Downloads\zionex-zoe-1.0.0-grace-chapel-B1234.zip
  powershell -ExecutionPolicy Bypass -File install.ps1 -Release <zip> -Domain church.example.org -Email you@example.org
#>
param(
  [Parameter(Mandatory = $true)][string]$Release,              # the release ZIP, or a folder holding server\
  [ValidateSet('network', 'this-pc')][string]$Reach = 'network', # network: phones and other PCs use it; this-pc: only this PC
  [string]$Brand = 'ZionEX Zoe',                               # task, firewall and certificate names
  [string]$Slug = 'ZionEXZoe',                                 # the same without spaces (folder and Windows service)
  [string]$Dir = "C:\$Slug",
  [string]$Domain = '',                                        # internet name (e.g. church.example.org): a free Let's Encrypt certificate
  [string]$Email = '',                                         # for Let's Encrypt notices (with -Domain)
  [int]$Workers = 6,                                           # PHP worker processes (each serves one request at a time)
  [string]$CaddyVersion = '2.10.0',                            # Caddy web server build from GitHub (checksum-verified)
  [string]$PgVersion = '17.6-1',                               # PostgreSQL build from get.enterprisedb.com (binaries ZIP)
  [int]$PgPort = 0,                                            # 0: 5432, or the next free port when another database uses it
  [switch]$Ci,                                                 # automated test: no questions at the end, no firewall
  [switch]$SkipBackup,                                         # updates only: no backup first (not recommended)
  [string]$OfflinePack = ''                                    # backup route: a folder made by offline-pack.ps1 (PHP, PostgreSQL, Caddy)
)
$ErrorActionPreference = 'Stop'
[Net.ServicePointManager]::SecurityProtocol = [Net.ServicePointManager]::SecurityProtocol -bor [Net.SecurityProtocolType]::Tls12
$ProgressPreference = 'SilentlyContinue'
function Say($m) { Write-Host "`n==> $m" -ForegroundColor Cyan }
function Die($m) { Write-Host "`nStopped: $m" -ForegroundColor Red; exit 1 }
function Set-EnvValue($file, $key, $value) {  # replace KEY=... in .env, or add it
  $t = Get-Content $file -Raw
  if ($t -match "(?m)^$key=") { $t = $t -replace "(?m)^$key=.*$", "$key=$value" } else { $t = $t.TrimEnd() + "`n$key=$value`n" }
  Set-Content $file $t -NoNewline
}
function Get-EnvValue($file, $key) {
  $m = Select-String -Path $file -Pattern "^$key=(.*)$" | Select-Object -Last 1
  if ($m) { return $m.Matches[0].Groups[1].Value.Trim() } else { return '' }
}
function Run($exe, [string[]]$argv, $cwd = $null) {
  if (-not $cwd) { $cwd = (Get-Location).Path }  # Windows PowerShell 5.1 compatible (no ??)
  $p = Start-Process -FilePath $exe -ArgumentList $argv -WorkingDirectory $cwd -NoNewWindow -Wait -PassThru
  if ($p.ExitCode -ne 0) { Die "$exe $($argv -join ' ') failed (exit $($p.ExitCode))" }
}
$admin = ([Security.Principal.WindowsPrincipal][Security.Principal.WindowsIdentity]::GetCurrent()).IsInRole([Security.Principal.WindowsBuiltInRole]::Administrator)
if (-not $admin) { Die 'Right-click PowerShell and choose "Run as administrator", then run this again.' }
$PhpDir = "$Dir\php"          # Zoe's own PHP, PostgreSQL and web server: another program's (or the Suite's) are left alone
$PgDir = "$Dir\pgsql"; $PgData = "$Dir\pgdata"
New-Item -ItemType Directory -Force $Dir, "$Dir\tmp", "$Dir\downloads" | Out-Null
$dl = "$Dir\downloads"
function Get-Download($url, $file) {
  if (Test-Path $file) { return }
  try { Invoke-WebRequest $url -OutFile $file }
  catch {
    Remove-Item $file -Force -ErrorAction SilentlyContinue
    Die "Could not download $(Split-Path $file -Leaf) from $(([uri]$url).Host) (no internet, or the site cannot be reached). Use the offline pack instead: run again with -OfflinePack <folder>, or put the offline-pack folder beside setup.exe (installation guide)."
  }
}
# The backup route: with no internet, everything comes from an offline pack made beforehand with offline-pack.ps1 on a
# PC that has internet, each file checked against the fingerprint recorded when it was downloaded.
$pack = $null
if ($OfflinePack) {
  $manifest = Join-Path $OfflinePack 'offline-pack.json'
  if (-not (Test-Path $manifest)) { Die "No offline-pack.json in $OfflinePack. Make the pack with offline-pack.ps1." }
  $pack = Get-Content $manifest -Raw | ConvertFrom-Json
  foreach ($f in $pack.files) {
    $from = Join-Path $OfflinePack $f.file
    if (-not (Test-Path $from) -or (Get-FileHash $from -Algorithm SHA256).Hash.ToLower() -ne $f.sha256.ToLower()) { Die "$($f.file) in the offline pack is missing or damaged (fingerprint differs). Copy the pack again." }
    Copy-Item $from (Join-Path $dl $f.file) -Force
  }
  $PgVersion = $pack.postgresql; $CaddyVersion = $pack.caddy
  Say "   Using the offline pack in $OfflinePack (made $($pack.made)): nothing is downloaded"
}

# The release first: nothing is installed from a ZIP that cannot run.
$src = $Release
if ($Release -like '*.zip') {
  $src = "$Dir\release-extract"; if (Test-Path $src) { Remove-Item $src -Recurse -Force }
  Expand-Archive $Release -DestinationPath $src -Force
  $artisan = Get-ChildItem $src -Recurse -Filter artisan -Depth 3 | Where-Object { $_.Directory.Name -eq 'server' } | Select-Object -First 1
  if (-not $artisan) { Die 'No server\artisan in the release ZIP.' }
  $src = $artisan.Directory.Parent.FullName
}
if (-not (Test-Path "$src\server\artisan")) { Die "No server\artisan under $src." }
if (-not (Test-Path "$src\server\vendor\autoload.php")) { Die 'The release has no PHP libraries (vendor\): use the release ZIP from SyncLytics, which carries them.' }
if (-not (Test-Path "$src\server\public\app-build\index.html")) { Die 'The release has no screens (public\app-build): use the release ZIP from SyncLytics.' }
$update = Test-Path "$Dir\server\.env"

# ---------------------------------------------------------------------------------------------------------------
Say '1/9 PostgreSQL 17 (why: the database where everything the church records is kept)'
$pgBin = "$PgDir\bin"
if (-not (Test-Path "$pgBin\pg_ctl.exe")) {
  $zip = "$dl\postgresql-$PgVersion-binaries.zip"
  Get-Download "https://get.enterprisedb.com/postgresql/postgresql-$PgVersion-windows-x64-binaries.zip" $zip
  Expand-Archive $zip -DestinationPath "$Dir\pg-extract" -Force
  Move-Item "$Dir\pg-extract\pgsql" $PgDir -Force
  Remove-Item "$Dir\pg-extract" -Recurse -Force
}
# The port: the one in .env on an update; otherwise 5432, or the next free one when another database already uses it.
if ($update) { $PgPort = [int](Get-EnvValue "$Dir\server\.env" 'DB_PORT') }
elseif ($PgPort -eq 0) {
  $PgPort = 5432
  while (Get-NetTCPConnection -LocalPort $PgPort -State Listen -ErrorAction SilentlyContinue) { $PgPort++; if ($PgPort -gt 5450) { Die 'No free port for the database between 5432 and 5450.' } }
}
$secrets = "$Dir\installer-secrets.txt"  # this installation's database passwords; administrators only
if (-not (Test-Path "$PgData\PG_VERSION")) {
  $superPw = -join ((48..57) + (65..90) + (97..122) | Get-Random -Count 24 | ForEach-Object { [char]$_ })
  $pwFile = "$Dir\tmp\pw.txt"; Set-Content $pwFile $superPw -NoNewline
  Run "$pgBin\initdb.exe" @('-D', $PgData, '-U', 'postgres', '--pwfile', $pwFile, '-E', 'UTF8', '--locale=C', '-A', 'scram-sha-256')
  Remove-Item $pwFile
  Add-Content $secrets "postgres superuser password: $superPw"
  Run "$pgBin\pg_ctl.exe" @('register', '-N', "$($Slug)DB", '-D', $PgData, '-S', 'auto', '-o', "`"-p $PgPort`"")
}
Start-Service "$($Slug)DB" -ErrorAction SilentlyContinue
icacls $secrets /inheritance:r /grant:r 'Administrators:F' 'SYSTEM:F' | Out-Null
foreach ($i in 1..30) { & "$pgBin\pg_isready.exe" -h 127.0.0.1 -p $PgPort -q; if ($LASTEXITCODE -eq 0) { break }; Start-Sleep 1 }

# ---------------------------------------------------------------------------------------------------------------
Say '2/9 PHP 8.4 (why: the language Zoe is written in)'
if (-not (Test-Path "$PhpDir\php.exe")) {
  if ($pack) { $phpZip = $pack.php; $phpSha = ($pack.files | Where-Object { $_.file -eq $phpZip }).sha256 }
  else {
    try { $rel = Invoke-RestMethod 'https://windows.php.net/downloads/releases/releases.json' }
    catch { Die 'Could not reach windows.php.net (no internet, or the site cannot be reached). Use the offline pack instead: run again with -OfflinePack <folder> (installation guide).' }
    $build = $rel.'8.4'.'nts-vs17-x64'; $phpZip = $build.zip.path; $phpSha = $build.zip.sha256
  }
  $zip = "$dl\$phpZip"
  Get-Download "https://windows.php.net/downloads/releases/$phpZip" $zip
  if ((Get-FileHash $zip -Algorithm SHA256).Hash.ToLower() -ne $phpSha.ToLower()) { Remove-Item $zip -Force; Die 'The PHP download is damaged (checksum differs). Run again.' }
  Expand-Archive $zip -DestinationPath $PhpDir -Force
}
$ini = "$PhpDir\php.ini"
if (-not (Test-Path $ini)) { Copy-Item "$PhpDir\php.ini-production" $ini }
$iniText = Get-Content $ini -Raw
foreach ($ext in 'curl', 'fileinfo', 'gd', 'intl', 'mbstring', 'openssl', 'pdo_pgsql', 'pgsql', 'sodium', 'zip') {
  $iniText = $iniText -replace "(?m)^;extension=$ext\s*$", "extension=$ext"
}
# Sermon audio for the podcast: up to PODCAST_MAX_MB (200) per file.
$iniText = $iniText -replace '(?m)^;?extension_dir = "ext"', 'extension_dir = "ext"' -replace '(?m)^memory_limit = .*', 'memory_limit = 512M' `
  -replace '(?m)^upload_max_filesize = .*', 'upload_max_filesize = 200M' -replace '(?m)^post_max_size = .*', 'post_max_size = 210M' `
  -replace '(?m)^max_input_time = .*', 'max_input_time = 600' `
  -replace '(?m)^;?date\.timezone =.*', 'date.timezone = Africa/Accra' -replace '(?m)^;?upload_tmp_dir =.*', "upload_tmp_dir = `"$Dir\tmp`"" `
  -replace '(?m)^;?sys_temp_dir =.*', "sys_temp_dir = `"$Dir\tmp`""
$iniText = $iniText -replace '(?m)^;zend_extension=opcache\s*$', 'zend_extension=opcache'
if ($iniText -notmatch '(?m)^; SyncLytics speed settings') {
  $iniText += "`r`n; SyncLytics speed settings`r`nopcache.enable=1`r`nopcache.memory_consumption=192`r`nopcache.interned_strings_buffer=16`r`nopcache.max_accelerated_files=20000`r`nopcache.validate_timestamps=1`r`nopcache.revalidate_freq=60`r`nrealpath_cache_size=4096K`r`nrealpath_cache_ttl=600`r`n"
}
Set-Content $ini $iniText
$php = "$PhpDir\php.exe"
if (-not (& $php -m | Select-String -Pattern '^pdo_pgsql$')) { Die 'PHP cannot load pdo_pgsql: check php.ini.' }
if (-not (& $php -m | Select-String -Pattern '^sodium$')) { Die 'PHP cannot load sodium (backups and the licence need it): check php.ini.' }

# ---------------------------------------------------------------------------------------------------------------
Say '3/9 Caddy web server (why: serves Zoe over https, so passwords and members'' details cannot be read on the network)'
# Stop what an earlier installation started (its files are in use while it runs).
Get-ScheduledTask -TaskName "$Brand *" -ErrorAction SilentlyContinue | ForEach-Object { Stop-ScheduledTask -InputObject $_ -ErrorAction SilentlyContinue }
Get-Process caddy, php, php-cgi -ErrorAction SilentlyContinue | Where-Object { $_.Path -like "$Dir\*" } | Stop-Process -Force
$caddy = "$Dir\caddy\caddy.exe"
if (-not (Test-Path $caddy) -or -not ((& $caddy version) -match "^v$([regex]::Escape($CaddyVersion))\b")) {
  $name = "caddy_$($CaddyVersion)_windows_amd64.zip"
  $base = "https://github.com/caddyserver/caddy/releases/download/v$CaddyVersion"
  $zip = "$dl\$name"; $sums = "$dl\caddy_$($CaddyVersion)_checksums.txt"
  Get-Download "$base/$name" $zip
  Get-Download "$base/caddy_$($CaddyVersion)_checksums.txt" $sums
  $want = ((Get-Content $sums | Where-Object { $_ -match "\s$([regex]::Escape($name))$" }) -split '\s+')[0]
  if (-not $want -or (Get-FileHash $zip -Algorithm SHA512).Hash.ToLower() -ne $want.ToLower()) { Remove-Item $zip, $sums -Force; Die 'The Caddy download is damaged (checksum differs). Run again.' }
  Expand-Archive $zip -DestinationPath "$Dir\caddy" -Force
}
# The web server's data holds this server's certificate authority key: administrators and the system only.
New-Item -ItemType Directory -Force "$Dir\caddy\data" | Out-Null
icacls "$Dir\caddy\data" /inheritance:r /grant:r 'Administrators:(OI)(CI)F' 'SYSTEM:(OI)(CI)F' | Out-Null
$lanIp = (Get-NetIPAddress -AddressFamily IPv4 | Where-Object { $_.PrefixOrigin -in 'Dhcp', 'Manual' -and $_.IPAddress -notlike '169.*' } | Select-Object -First 1).IPAddress
$hostName = $env:COMPUTERNAME.ToLower()
$thisPc = ($Reach -eq 'this-pc') -or $Ci
if ($Domain) { $sites = @($Domain.ToLower()) }
elseif ($thisPc) { $sites = @('localhost') }
else { $sites = @(@($lanIp, $hostName) | Where-Object { $_ }) }
$siteUrl = "https://$($sites[0])"
$pub = "$Dir\server\public" -replace '\\', '/'; $data = "$Dir\caddy\data" -replace '\\', '/'
$global = @('admin off', 'skip_install_trust', "storage file_system `"$data`"",
  "log {`n`t`toutput file `"$(($Dir -replace '\\', '/'))/caddy/caddy.log`" {`n`t`t`troll_size 10MiB`n`t`t`troll_keep 5`n`t`t}`n`t}")
if ($thisPc -and -not $Domain) { $global += 'default_bind 127.0.0.1' }
function PortOwners($port) {
  Get-NetTCPConnection -LocalPort $port -State Listen -ErrorAction SilentlyContinue | ForEach-Object {
    $n = (Get-Process -Id $_.OwningProcess -ErrorAction SilentlyContinue).Name
    if ($n -ne 'caddy') { if ($_.OwningProcess -eq 4) { 'a Windows service (http.sys, e.g. IIS)' } else { "$n (process $($_.OwningProcess))" } }
  } | Select-Object -Unique
}
$busy443 = PortOwners 443
if ($busy443) { Die "Port 443 (https) is already used by: $($busy443 -join ', '). Stop that program or service (or install Zoe on another computer), then run this again." }
# Port 80 only sends visitors on to https and hands out the certificate on a network; Zoe works without it.
$busy80 = PortOwners 80
$use80 = (-not $busy80) -and ((-not $thisPc) -or $Domain)
if (-not $use80) { $global += 'auto_https disable_redirects' }
if ($busy80 -and -not $thisPc) { Write-Warning "Port 80 is used by $($busy80 -join ', '): Zoe runs on https only, and devices get its certificate as a file (installation guide)." }
if ($Domain -and $Email) { $global += "email $Email" }
$tls = if ($Domain) { '' } else { "`ttls internal" }
$fpm = (1..$Workers | ForEach-Object { "127.0.0.1:$(9100 + $_)" }) -join ' '
$caddyfile = @"
# Written by install.ps1: changes are lost on the next update.
{
`t$($global -join "`n`t")
`tpki {
`t`tca local {
`t`t`tname "$Brand on $hostName"
`t`t`troot_cn "$Brand $hostName Root"
`t`t`tintermediate_cn "$Brand $hostName Intermediate"
`t`t}
`t}
}
"@
if (-not $Domain -and $use80) {
  # Plain http only hands out this server's certificate (so phones and PCs can trust it) and sends everything else to https.
  $caddyfile += @"

$(($sites | ForEach-Object { "http://$_" }) -join ', ') {
`thandle /ca.crt {
`t`troot * "$data/pki/authorities/local"
`t`trewrite * /root.crt
`t`theader Content-Type application/x-x509-ca-cert
`t`tfile_server
`t}
`thandle {
`t`tredir https://{host}{uri} permanent
`t}
}
"@
}
$caddyfile += @"

$($sites -join ', ') {
$tls
`troot * "$pub"
`tencode zstd gzip
`trequest_body {
`t`tmax_size 210MB
`t}
`theader -Server
`t# The screens' files change name with each release, so browsers keep them for a year.
`t@versioned path /app-build/assets/*
`theader @versioned Cache-Control `"public, max-age=31536000, immutable`"
`t# Hidden files (.env, .user.ini and the like) never leave the server.
`t@hidden {
`t`tpath_regexp /\.
`t`tnot path /.well-known/*
`t}
`thandle @hidden {
`t`trespond 404
`t}
`thandle {
`t`tphp_fastcgi $fpm {
`t`t`tlb_policy least_conn
`t`t`tlb_try_duration 10s
`t`t`tread_timeout 600s
`t`t}
`t`tfile_server
`t}
}
"@
Set-Content "$Dir\Caddyfile" $caddyfile
$prev = $ErrorActionPreference; $ErrorActionPreference = 'Continue'
$validation = & $caddy validate --config "$Dir\Caddyfile" --adapter caddyfile 2>&1 | Out-String
$valid = $LASTEXITCODE -eq 0
$ErrorActionPreference = $prev
if (-not $valid) { Write-Host $validation; Die 'The web server settings are not valid (see above).' }
Set-Content "$Dir\php-worker.cmd" @"
@echo off
rem Written by install.ps1: one PHP worker for the web server, on the port given. Restarts PHP if it stops.
set PHP_FCGI_MAX_REQUESTS=0
rem PHP on Windows comes without an OpenSSL configuration: without one it cannot make keys (member app notifications).
set OPENSSL_CONF=$Dir\server\resources\openssl\openssl.cnf
:run
"$PhpDir\php-cgi.exe" -b 127.0.0.1:%1
ping -n 3 127.0.0.1 >nul
goto run
"@

# ---------------------------------------------------------------------------------------------------------------
Say "4/9 The software in $Dir\server"
# An update: back up first, with the version still installed, so a failed update can be undone.
if ($update -and (Test-Path "$Dir\server\artisan") -and -not $SkipBackup) {
  Say '   Backing up before the update (why: so the update can be undone)'
  Start-Service "$($Slug)DB" -ErrorAction SilentlyContinue
  Push-Location "$Dir\server"; & $php artisan zoe:backup --by="Before the update" --no-interaction; $ok = $LASTEXITCODE -eq 0; Pop-Location
  if (-not $ok) { Die 'The backup before the update failed, so nothing was changed. Fix it (Church > Backups says why), or run the update again with -SkipBackup after taking a backup yourself.' }
}
# Code is replaced; .env and storage (uploads, recordings, backups, logs) are kept on updates.
robocopy "$src\server" "$Dir\server" /MIR /XD "$src\server\storage" "$src\server\vendor" /XF .env .env.from-backup /NFL /NDL /NJH /NJS /NP | Out-Null
if ($LASTEXITCODE -ge 8) { Die 'Copying the software failed.' }
robocopy "$src\server\vendor" "$Dir\server\vendor" /MIR /NFL /NDL /NJH /NJS /NP | Out-Null
if ($LASTEXITCODE -ge 8) { Die 'Copying the libraries failed.' }
$sslConf = "$Dir\server\resources\openssl\openssl.cnf"
$env:OPENSSL_CONF = $sslConf
foreach ($d in 'storage\app\private', 'storage\app\public', 'storage\app\backups', 'storage\framework\cache', 'storage\framework\sessions', 'storage\framework\views', 'storage\logs', 'bootstrap\cache') {
  New-Item -ItemType Directory -Force "$Dir\server\$d" | Out-Null
}
# The church's files, backups and settings: administrators and the system only (Zoe runs as the system).
icacls "$Dir\server\storage" /inheritance:r /grant:r 'Administrators:(OI)(CI)F' 'SYSTEM:(OI)(CI)F' | Out-Null
Set-Location "$Dir\server"

# ---------------------------------------------------------------------------------------------------------------
Say '5/9 Database user and settings (.env)'
if (-not $update) {
  $dbPw = -join ((48..57) + (65..90) + (97..122) | Get-Random -Count 24 | ForEach-Object { [char]$_ })
  $super = ((Get-Content $secrets | Where-Object { $_ -like 'postgres superuser password:*' } | Select-Object -Last 1) -split ': ', 2)[1]
  $env:PGPASSWORD = $super
  # CREATEDB: the weekly restore drill puts the newest backup into a scratch database and drops it again.
  & "$pgBin\psql.exe" -h 127.0.0.1 -p $PgPort -U postgres -qc "DO `$`$BEGIN IF NOT EXISTS (SELECT FROM pg_roles WHERE rolname='zoe') THEN CREATE ROLE zoe LOGIN PASSWORD '$dbPw' CREATEDB; ELSE ALTER ROLE zoe PASSWORD '$dbPw' CREATEDB; END IF; END`$`$;"
  if (-not (& "$pgBin\psql.exe" -h 127.0.0.1 -p $PgPort -U postgres -tAc "SELECT 1 FROM pg_database WHERE datname='zoe'")) {
    & "$pgBin\createdb.exe" -h 127.0.0.1 -p $PgPort -U postgres -O zoe zoe
  }
  Remove-Item Env:PGPASSWORD
  Add-Content $secrets "zoe database password: $dbPw"
  $envText = Get-Content .env.example -Raw
  $set = @{ APP_ENV = 'production'; APP_DEBUG = 'false'; DB_HOST = '127.0.0.1'; DB_PORT = "$PgPort"; DB_DATABASE = 'zoe'; DB_USERNAME = 'zoe';
    DB_PASSWORD = $dbPw; BACKUP_PG_BIN = $pgBin; LOG_LEVEL = 'warning' }
  foreach ($k in $set.Keys) { $envText = $envText -replace "(?m)^$k=.*$", "$k=$($set[$k])" }
  Set-Content .env $envText -NoNewline
}
icacls "$Dir\server\.env" /inheritance:r /grant:r 'Administrators:F' 'SYSTEM:F' | Out-Null
# Every run (also updates): the https address and secure cookies.
Set-EnvValue .env 'APP_URL' $siteUrl
Set-EnvValue .env 'SESSION_SECURE_COOKIE' 'true'

# ---------------------------------------------------------------------------------------------------------------
Say '6/9 Keys (made once, never changed: they are in every backup)'
if (-not (Select-String -Path .env -Pattern '^APP_KEY=base64' -Quiet)) { Run $php @('artisan', 'key:generate', '--force', '--no-interaction') }
Run $php @('artisan', 'zoe:audit-key', '--no-interaction')
$passphrase = & $php artisan zoe:backup:key --no-interaction

# ---------------------------------------------------------------------------------------------------------------
Say '7/9 Database structure'
Run $php @('artisan', 'migrate', '--force', '--no-interaction')
& $php artisan storage:link --no-interaction 2>&1 | Out-Null
Run $php @('artisan', 'optimize', '--no-interaction')

# ---------------------------------------------------------------------------------------------------------------
Say '8/9 Start automatically with Windows (web server, PHP workers, scheduler)'
$settings = New-ScheduledTaskSettingsSet -ExecutionTimeLimit ([TimeSpan]::Zero) -RestartCount 999 -RestartInterval (New-TimeSpan -Minutes 1) -AllowStartIfOnBatteries -DontStopIfGoingOnBatteries
$principal = New-ScheduledTaskPrincipal -UserId 'SYSTEM' -LogonType ServiceAccount -RunLevel Highest
$trigger = New-ScheduledTaskTrigger -AtStartup
# The scheduler sends messages, payments and receipts, checks in the licence and makes the nightly backup.
$tasks = [ordered]@{ "$Brand Scheduler" = @($php, 'artisan schedule:work', "$Dir\server") }
foreach ($i in 1..$Workers) { $tasks["$Brand PHP $i"] = @("$env:SystemRoot\System32\cmd.exe", "/c `"`"$Dir\php-worker.cmd`" $(9100 + $i)`"", "$Dir\server") }
$tasks["$Brand Web"] = @($caddy, "run --config `"$Dir\Caddyfile`" --adapter caddyfile", "$Dir\caddy")
Get-ScheduledTask -TaskName "$Brand *" -ErrorAction SilentlyContinue | Where-Object { -not $tasks.Contains($_.TaskName) } | Unregister-ScheduledTask -Confirm:$false
foreach ($name in $tasks.Keys) {
  Unregister-ScheduledTask -TaskName $name -Confirm:$false -ErrorAction SilentlyContinue
  Register-ScheduledTask -TaskName $name -Trigger $trigger -Settings $settings -Principal $principal `
    -Action (New-ScheduledTaskAction -Execute $tasks[$name][0] -Argument $tasks[$name][1] -WorkingDirectory $tasks[$name][2]) | Out-Null
  Start-ScheduledTask -TaskName $name
}
[Environment]::SetEnvironmentVariable('OPENSSL_CONF', $sslConf, 'Machine')
if (-not $Domain) {
  $root = "$Dir\caddy\data\pki\authorities\local\root.crt"
  foreach ($i in 1..30) { if (Test-Path $root) { break }; Start-Sleep 2 }
  if (-not (Test-Path $root)) { Die "The web server did not start: run `"$caddy`" run --config `"$Dir\Caddyfile`" in a window to see why." }
  Import-Certificate -FilePath $root -CertStoreLocation Cert:\LocalMachine\Root | Out-Null
  Copy-Item $root "$Dir\$Slug-certificate.crt" -Force
}
Remove-NetFirewallRule -DisplayName "$Brand server" -ErrorAction SilentlyContinue
if ((-not $thisPc -or $Domain) -and -not $Ci) {
  $profiles = if ($Domain) { 'Any' } else { @('Private', 'Domain') }
  $ports = if ($use80) { @(80, 443) } else { @(443) }
  New-NetFirewallRule -DisplayName "$Brand server" -Direction Inbound -Protocol TCP -LocalPort $ports -Action Allow -Profile $profiles | Out-Null
}

# ---------------------------------------------------------------------------------------------------------------
Say '9/9 Check'
$ok = $false
$check = if ($Domain) { 'https://127.0.0.1/up' } else { "$siteUrl/up" }
if ($Domain) { [Net.ServicePointManager]::ServerCertificateValidationCallback = { $true } }
foreach ($i in 1..30) {
  try {
    $req = [Net.HttpWebRequest]::Create($check); $req.Timeout = 5000; if ($Domain) { $req.Host = $sites[0] }
    $res = $req.GetResponse(); $code = [int]$res.StatusCode; $res.Close()
    if ($code -eq 200) { $ok = $true; break }
  } catch { Start-Sleep 2 }
}
[Net.ServicePointManager]::ServerCertificateValidationCallback = $null
if (-not $ok) {
  Write-Host "`nTasks:"; Get-ScheduledTask -TaskName "$Brand *" | ForEach-Object { $i = $_ | Get-ScheduledTaskInfo; Write-Host "  $($_.TaskName): $($_.State), last result $($i.LastTaskResult)" }
  foreach ($log in "$Dir\caddy\caddy.log", "$Dir\server\storage\logs\laravel.log") { if (Test-Path $log) { Write-Host "Last lines of ${log}:"; Get-Content $log -Tail 15 | ForEach-Object { Write-Host "  $_" } } }
  Die "Zoe does not answer on $check (details above). Logs: $Dir\caddy\caddy.log and $Dir\server\storage\logs\laravel.log."
}
Write-Host "`nDone. Zoe: $siteUrl/app/" -ForegroundColor Green
Write-Host "Passwords made for this installation are in $secrets (administrators only)."
if (-not $Domain -and -not $thisPc) {
  $how = if ($use80) { "open http://$($sites[0])/ca.crt once and trust it" } else { "copy $Dir\$Slug-certificate.crt to each device once and trust it" }
  Write-Host "Phones and other PCs: $how (installation guide)." -ForegroundColor Yellow
}
if (-not ($passphrase -match 'already set')) { Write-Host ($passphrase -join "`n") -ForegroundColor Yellow }
if (-not $update -and -not $Ci) {
  Say 'Last step: the church and its first super admin'
  $church = Read-Host "The church or denomination's name"
  & $php artisan zoe:install $church
  $ownerEmail = Read-Host "The super admin's e-mail address"
  $ownerName = Read-Host "The super admin's full name"
  & $php artisan zoe:super-admin $ownerEmail $ownerName
  Write-Host 'Next: send the installation code above to SyncLytics for the licence key, then enter it under Church > Licence.'
  Read-Host 'Press Enter to close this window'
}
