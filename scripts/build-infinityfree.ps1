<#
.SYNOPSIS
  Builds dist\rice-moto-infinityfree.zip, ready for InfinityFree "Upload & Unzip" into htdocs.

.DESCRIPTION
  - Rebuilds the Tailwind CSS (when Node/npm is available).
  - Checks that Composer's vendor\ folder (PHPMailer) exists and regenerates the class autoloader.
  - Generates database\infinityfree_import.sql from schema.sql + seed.sql without
    CREATE DATABASE / USE lines (InfinityFree users cannot run those).
  - Copies only the files the site needs (no .env, logs, node_modules, tests, scripts).
  - Adds a one-time installer at public\install-<random>.php.
  - Zips with forward-slash paths (Compress-Archive on Windows PowerShell 5.1 writes
    backslashes, which unzip into broken folder names on Linux hosts).

.EXAMPLE
  powershell -ExecutionPolicy Bypass -File scripts\build-infinityfree.ps1
#>
[CmdletBinding()]
param(
    [switch]$SkipCss
)

$ErrorActionPreference = 'Stop'
$root = Split-Path -Parent $PSScriptRoot
$dist = Join-Path $root 'dist'
$stage = Join-Path $dist 'htdocs'
$zipPath = Join-Path $dist 'rice-moto-infinityfree.zip'
$utf8NoBom = New-Object System.Text.UTF8Encoding($false)

function Step([string]$text) { Write-Host "==> $text" -ForegroundColor Cyan }

# 1. CSS ---------------------------------------------------------------------
if (-not $SkipCss) {
    if (Get-Command npm -ErrorAction SilentlyContinue) {
        Step 'Building Tailwind CSS'
        Push-Location $root
        try {
            if (-not (Test-Path (Join-Path $root 'node_modules\.bin'))) { npm install --no-audit --no-fund | Out-Host }
            npm run build:css | Out-Host
            if ($LASTEXITCODE -ne 0) { throw 'npm run build:css failed.' }
        } finally { Pop-Location }
    } else {
        Write-Warning 'npm not found: using the existing public\assets\css\tailwind.css.'
    }
}
if (-not (Test-Path (Join-Path $root 'public\assets\css\tailwind.css'))) {
    throw 'public\assets\css\tailwind.css is missing. Install Node.js and run: npm install; npm run build:css'
}

# 2. Composer vendor -----------------------------------------------------------
Step 'Checking vendor\ (PHPMailer)'
if (-not (Test-Path (Join-Path $root 'vendor\autoload.php')) -or -not (Test-Path (Join-Path $root 'vendor\phpmailer\phpmailer\src\PHPMailer.php'))) {
    throw 'vendor\ is missing or incomplete. Run "composer install --no-dev --optimize-autoloader" first.'
}
# Development tools (PHPUnit, PHPStan) are installed in vendor\ too, but must not be uploaded.
# Composer lists them in installed.json; they are left out when vendor\ is copied below.
$installedJson = Get-Content -Raw (Join-Path $root 'vendor\composer\installed.json') | ConvertFrom-Json
$devPackages = @($installedJson.'dev-package-names' | Where-Object { $_ })
$hasComposer = [bool](Get-Command composer -ErrorAction SilentlyContinue)
# Classes in src\services and src\models load through Composer's class map. It is regenerated
# without dev packages just before vendor\ is copied (step 5), so a newly added class file is
# never missing on the live site and the live autoloader never points at a dev tool.
if ($hasComposer) {
    Step "Found $($devPackages.Count) development package(s) to leave out of the upload"
} elseif ($devPackages.Count) {
    throw 'Composer not found, and vendor\ has development packages whose autoloader would break the live site. Install Composer, or run "composer install --no-dev" first.'
} else {
    $classMap = Get-Content -Raw (Join-Path $root 'vendor\composer\autoload_classmap.php')
    $missing = Get-ChildItem (Join-Path $root 'src\services'), (Join-Path $root 'src\models') -Filter *.php |
        Where-Object { $classMap -notmatch [regex]::Escape($_.Name) }
    if ($missing) {
        throw ('Composer not found and the class map is out of date (' + (($missing | ForEach-Object Name) -join ', ') + '). Install Composer and run "composer dump-autoload".')
    }
    Write-Warning 'composer not found: using the existing class map (it lists every service file).'
}

# 3. PHP syntax check (uses XAMPP PHP when present) -----------------------------
$php = @('C:\xampp\php\php.exe', (Get-Command php -ErrorAction SilentlyContinue | Select-Object -ExpandProperty Source -First 1)) |
    Where-Object { $_ -and (Test-Path $_) } | Select-Object -First 1
if ($php) {
    Step "Linting PHP files with $php"
    $bad = @()
    Get-ChildItem -Path (Join-Path $root 'public'), (Join-Path $root 'src'), (Join-Path $root 'deploy') -Recurse -Filter *.php | ForEach-Object {
        $out = & $php -l $_.FullName 2>&1
        if ($LASTEXITCODE -ne 0) { $bad += "$($_.FullName): $out" }
    }
    if ($bad.Count) { $bad | ForEach-Object { Write-Host $_ -ForegroundColor Red }; throw 'PHP syntax errors found.' }
} else {
    Write-Warning 'php.exe not found: skipping syntax check.'
}

# 4. Import SQL ----------------------------------------------------------------
Step 'Generating database\infinityfree_import.sql'
$schema = [IO.File]::ReadAllText((Join-Path $root 'database\schema.sql'))
$seed = [IO.File]::ReadAllText((Join-Path $root 'database\seed.sql'))
$strip = {
    param($sql)
    $sql = $sql -replace '(?im)^\s*CREATE\s+DATABASE\b[^;]*;\s*$', ''
    $sql = $sql -replace '(?im)^\s*USE\s+[`\w]+\s*;\s*$', ''
    $sql = $sql -replace '(?i)\bCREATE\s+TABLE\s+(?!IF\s+NOT\s+EXISTS)', 'CREATE TABLE IF NOT EXISTS '
    $sql.Trim()
}
$import = @(
    "-- Rice Mo'To database for InfinityFree / shared hosting (generated $(Get-Date -Format 'yyyy-MM-dd HH:mm')).",
    '-- Import into your EXISTING database (phpMyAdmin -> select if0_..._db -> Import),',
    '-- or let public/install-*.php import it for you. Safe to run more than once.',
    'SET NAMES utf8mb4;',
    'SET FOREIGN_KEY_CHECKS=0;',
    '',
    (& $strip $schema),
    '',
    (& $strip $seed),
    '',
    'SET FOREIGN_KEY_CHECKS=1;',
    ''
) -join "`n"
$importPath = Join-Path $root 'database\infinityfree_import.sql'
[IO.File]::WriteAllText($importPath, $import, $utf8NoBom)

# 5. Stage files ---------------------------------------------------------------
Step 'Staging files'
if (Test-Path $dist) { Get-ChildItem -Path $dist -Force | Remove-Item -Recurse -Force }
New-Item -ItemType Directory -Force -Path $stage | Out-Null

function Copy-Tree([string]$relative, [string[]]$excludeNames = @()) {
    $source = Join-Path $root $relative
    Get-ChildItem -Path $source -Recurse -File -Force | ForEach-Object {
        $rel = $_.FullName.Substring($root.Length + 1)
        foreach ($pattern in $excludeNames) { if ($rel -like $pattern) { return } }
        $target = Join-Path $stage $rel
        New-Item -ItemType Directory -Force -Path (Split-Path -Parent $target) | Out-Null
        Copy-Item -LiteralPath $_.FullName -Destination $target -Force
    }
}

Copy-Item (Join-Path $root '.htaccess') $stage
# .env.example goes in the package with every real-looking secret blanked: keys belong in the
# installer (which writes htdocs/.env), never in a file anyone with the zip can read.
$envExample = [IO.File]::ReadAllText((Join-Path $root '.env.example'))
$blanked = New-Object System.Collections.Generic.List[string]
$envExample = [regex]::Replace($envExample, '(?m)^([A-Z0-9_]*(?:KEY|SECRET|PASS|TOKEN|CLIENT_ID))=(.*?)(\r?)$', {
    param($m)
    $value = $m.Groups[2].Value.Trim().Trim('"')
    if ($value -eq '' -or $value -match '^(replace-with|your-)') { return $m.Value }
    $blanked.Add($m.Groups[1].Value)
    return $m.Groups[1].Value + '=' + $m.Groups[3].Value
})
[IO.File]::WriteAllText((Join-Path $stage '.env.example'), $envExample, $utf8NoBom)
if ($blanked.Count) {
    Write-Warning ('.env.example has real values for ' + ($blanked -join ', ') + '. They were left out of the package; enter them in the installer instead.')
}
Copy-Tree 'public' @('public\install-*.php', 'public\.well-known\*', 'public\uploads\menu\*')
Copy-Tree 'src' @('src\config\mail.php', 'src\storage\delivery-proofs\*')
$vendorExclude = @('vendor\phpmailer\phpmailer\get_oauth_token.php', 'vendor\phpmailer\phpmailer\docs\*', 'vendor\bin\*')
$vendorExclude += $devPackages | ForEach-Object { 'vendor\' + ($_ -replace '/', '\') + '\*' }
if ($hasComposer) {
    Step 'Copying vendor\ with a production autoloader'
    Push-Location $root
    try {
        composer dump-autoload --optimize --no-dev --no-interaction | Out-Host
        if ($LASTEXITCODE -ne 0) { throw 'composer dump-autoload --no-dev failed.' }
        Copy-Tree 'vendor' $vendorExclude
    } finally {
        # Put the local autoloader back, with dev tools, so "composer test" keeps working here.
        if ($devPackages.Count) {
            composer dump-autoload --optimize --no-interaction | Out-Host
            if ($LASTEXITCODE -ne 0) { Write-Warning 'Could not restore the local dev autoloader: run "composer dump-autoload".' }
        }
        Pop-Location
    }
} else {
    Copy-Tree 'vendor' $vendorExclude
}
foreach ($package in $devPackages) {
    if (Test-Path (Join-Path $stage ('vendor\' + ($package -replace '/', '\')))) { throw "Development package $package was staged for upload." }
}
New-Item -ItemType Directory -Force -Path (Join-Path $stage 'database') | Out-Null
Copy-Item $importPath (Join-Path $stage 'database\infinityfree_import.sql')
# The installer applies new files from here once (tracked in the schema_migrations table).
Copy-Tree 'database\migrations'
Copy-Item (Join-Path $root 'database\create_admin.php') (Join-Path $stage 'database\create_admin.php')

# Empty runtime folders (zips cannot hold empty folders, so add a placeholder).
foreach ($dir in @('var\log', 'var\sessions', 'src\storage\delivery-proofs')) {
    New-Item -ItemType Directory -Force -Path (Join-Path $stage $dir) | Out-Null
    [IO.File]::WriteAllText((Join-Path $stage "$dir\.gitkeep"), '', $utf8NoBom)
}
# Deny direct web access to private folders even if mod_rewrite is off.
foreach ($dir in @('src', 'database', 'var', 'vendor')) {
    [IO.File]::WriteAllText((Join-Path $stage "$dir\.htaccess"), "Require all denied`n", $utf8NoBom)
}

# 6. Installer -----------------------------------------------------------------
Step 'Adding one-time installer'
$bytes = New-Object byte[] 16
[Security.Cryptography.RandomNumberGenerator]::Create().GetBytes($bytes)
$key = -join ($bytes | ForEach-Object { $_.ToString('x2') })
$installerName = "install-$key.php"
$template = [IO.File]::ReadAllText((Join-Path $root 'deploy\infinityfree\install.php'))
$installer = $template.Replace("'__INSTALL_KEY__'", "'$key'")
[IO.File]::WriteAllText((Join-Path $stage "public\$installerName"), $installer, $utf8NoBom)

# 7. Zip with forward slashes, split into parts under InfinityFree's 10 MB upload limit
Step 'Creating zip parts'
Add-Type -AssemblyName System.IO.Compression
Add-Type -AssemblyName System.IO.Compression.FileSystem
$maxPartBytes = 9MB
$files = Get-ChildItem -Path $stage -Recurse -File -Force |
    Sort-Object @{ Expression = { if ($_.FullName -like "*\public\assets\images\*") { 1 } else { 0 } } }, FullName
$parts = @()
$zip = $null; $stream = $null; $partBytes = 0; $total = 0
function Close-Part { if ($script:zip) { $script:zip.Dispose(); $script:stream.Dispose(); $script:zip = $null } }
try {
    foreach ($file in $files) {
        if ($zip -and ($partBytes + $file.Length) -gt $maxPartBytes) { Close-Part }
        if (-not $zip) {
            $partPath = Join-Path $dist ('rice-moto-infinityfree-part{0}.zip' -f ($parts.Count + 1))
            $parts += $partPath
            $stream = [IO.File]::Open($partPath, [IO.FileMode]::Create)
            $zip = New-Object System.IO.Compression.ZipArchive($stream, [System.IO.Compression.ZipArchiveMode]::Create)
            $partBytes = 0
        }
        $entryName = $file.FullName.Substring($stage.Length + 1).Replace('\', '/')
        [void][System.IO.Compression.ZipFileExtensions]::CreateEntryFromFile($zip, $file.FullName, $entryName, [System.IO.Compression.CompressionLevel]::Optimal)
        $partBytes += $file.Length
        $total++
    }
} finally { Close-Part }

$partList = ($parts | ForEach-Object { '    {0}  ({1} MB)' -f (Split-Path -Leaf $_), [math]::Round((Get-Item $_).Length / 1MB, 2) }) -join "`r`n"
$notes = @"
Rice Mo'To - InfinityFree package
Built: $(Get-Date -Format 'yyyy-MM-dd HH:mm')   Files: $total

Upload & Unzip EACH of these into htdocs (each is under InfinityFree's 10 MB limit):
$partList

YOUR PRIVATE INSTALLER URL (do not share; delete it after setup):
    https://YOUR-DOMAIN/$installerName

Full steps: deploy\infinityfree\DEPLOY.md
"@
[IO.File]::WriteAllText((Join-Path $dist 'INSTALLER-URL.txt'), $notes, $utf8NoBom)

Write-Host ''
Write-Host "Done: $total files in $($parts.Count) zip part(s):" -ForegroundColor Green
Write-Host $partList
Write-Host "Installer (keep private): https://YOUR-DOMAIN/$installerName" -ForegroundColor Yellow
Write-Host "Saved to dist\INSTALLER-URL.txt. Follow deploy\infinityfree\DEPLOY.md."
