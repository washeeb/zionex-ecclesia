; ZionEX Zoe's Windows installer (setup.exe). Build with Inno Setup 6, from a release ZIP made by release:build:
;   iscc /DReleaseZip=C:\path\zionex-zoe-<version>-<church>-<build>.zip /DAppVersion=1.0.0 installer\windows\zoe-setup.iss
; It copies the release and install.ps1, asks two questions, then runs install.ps1 in a visible window. That window
; downloads PostgreSQL, PHP and Caddy from their official sites, unless an offline-pack folder lies beside setup.exe.

#ifndef Slug
  #define Slug "ZionEXZoe"
#endif
#ifndef Display
  #define Display "ZionEX Zoe"
#endif
#ifndef Publisher
  #define Publisher "SyncLytics"
#endif
#ifndef AppVersion
  #define AppVersion "0.0.0"
#endif
#ifndef ReleaseZip
  #error Pass /DReleaseZip=<path to the release ZIP>
#endif

[Setup]
AppId={{830B7436-DD2D-4A26-A82E-716C85F22C89}
AppName={#Display}
AppVersion={#AppVersion}
AppPublisher={#Publisher}
AppCopyright=Copyright (C) {#Publisher}
VersionInfoCompany={#Publisher}
VersionInfoProductName={#Display}
DefaultDirName=C:\{#Slug}
DisableDirPage=yes
DisableProgramGroupPage=yes
PrivilegesRequired=admin
ArchitecturesAllowed=x64compatible
ArchitecturesInstallIn64BitMode=x64compatible
OutputBaseFilename={#Slug}-setup-{#AppVersion}
SetupIconFile=app.ico
UninstallDisplayIcon={app}\installer\app.ico
Compression=lzma2
SolidCompression=yes
WizardStyle=modern
SetupLogging=yes
MinVersion=10.0

[Files]
Source: "{#ReleaseZip}"; DestDir: "{app}\installer"; DestName: "release.zip"; Flags: ignoreversion
Source: "install.ps1"; DestDir: "{app}\installer"; Flags: ignoreversion
Source: "app.ico"; DestDir: "{app}\installer"; Flags: ignoreversion

[Run]
Filename: "powershell.exe"; Parameters: "-NoProfile -ExecutionPolicy Bypass -File ""{app}\installer\install.ps1"" -Release ""{app}\installer\release.zip"" -Dir ""{app}"" -Reach {code:Reach}{code:InternetArgs}{code:PackArgs}"; \
  StatusMsg: "Installing the database, PHP and Zoe (this takes several minutes)…"; Flags: waituntilterminated

[UninstallRun]
; Stops and removes the tasks (web server, PHP workers, scheduler), the firewall rule, this server's own certificate
; authority from the trusted list and the database service; the folder with the database, files and backups is kept.
Filename: "powershell.exe"; Parameters: "-NoProfile -Command ""Get-ScheduledTask -TaskName '{#Display} *' -ErrorAction SilentlyContinue | ForEach-Object {{ Stop-ScheduledTask -InputObject $_; Unregister-ScheduledTask -InputObject $_ -Confirm:$false }; Get-Process caddy, php, php-cgi -ErrorAction SilentlyContinue | Where-Object {{ $_.Path -like '{app}\*' } | Stop-Process -Force; Get-ChildItem Cert:\LocalMachine\Root | Where-Object {{ $_.Subject -like 'CN={#Display} * Root*' } | Remove-Item; Remove-NetFirewallRule -DisplayName '{#Display} server' -ErrorAction SilentlyContinue; sc.exe stop {#Slug}DB; sc.exe delete {#Slug}DB"""; \
  Flags: runhidden; RunOnceId: "StopServices"

[Messages]
FinishedLabel=ZionEX Zoe is installed.%n%nOpen it at the address shown in the installation window (for example https://localhost/app/). The database, the church's files and the backups in C:\{#Slug} are kept if you uninstall.

[Code]
var
  ReachPage: TInputOptionWizardPage;
  NetPage: TInputQueryWizardPage;

procedure InitializeWizard;
begin
  ReachPage := CreateInputOptionPage(wpWelcome, 'Who will use Zoe on this computer?', 'Choose how it is reached (installation guide).',
    'On the church network, staff phones and other computers open Zoe on this computer. This computer only: nobody else can reach it.', True, False);
  ReachPage.Add('The church network: phones and other computers too');
  ReachPage.Add('This computer only');
  ReachPage.SelectedValueIndex := 0;
  NetPage := CreateInputQueryPage(ReachPage.ID, 'Reached from the internet?', 'Leave both empty when Zoe is used only inside the church.',
    'Only if this computer has an internet name pointing to it, with ports 80 and 443 forwarded to it by the router: type the name and an e-mail for certificate notices. Members can then use the member app from anywhere, and a free certificate is fetched and renewed by itself.');
  NetPage.Add('Internet name (for example church.example.org):', False);
  NetPage.Add('E-mail for certificate notices:', False);
end;

function Reach(Param: String): String;
begin
  if ReachPage.SelectedValueIndex = 1 then Result := 'this-pc' else Result := 'network';
end;

function InternetArgs(Param: String): String;
begin
  Result := '';
  if Trim(NetPage.Values[0]) <> '' then
    Result := ' -Domain "' + Lowercase(Trim(NetPage.Values[0])) + '" -Email "' + Trim(NetPage.Values[1]) + '"';
end;

{ The backup route: an offline-pack folder beside setup.exe (made with offline-pack.ps1) is used instead of
  downloading PHP, PostgreSQL and Caddy, for when there is no internet or the sites cannot be reached. }
function PackArgs(Param: String): String;
begin
  Result := '';
  if FileExists(ExpandConstant('{src}\offline-pack\offline-pack.json')) then
    Result := ' -OfflinePack "' + ExpandConstant('{src}\offline-pack') + '"';
end;
