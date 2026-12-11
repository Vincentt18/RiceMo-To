[CmdletBinding()]
param(
    [string]$BackupDirectory = (Join-Path $env:USERPROFILE 'Backups\Rice_Moto'),
    [int]$RetentionDays = 30
)

Set-StrictMode -Version Latest
$ErrorActionPreference = 'Stop'

if ($RetentionDays -lt 1) {
    throw 'RetentionDays must be at least one.'
}

$projectRoot = (Resolve-Path (Join-Path $PSScriptRoot '..')).Path
$envPath = Join-Path $projectRoot '.env'
if (-not (Test-Path -LiteralPath $envPath -PathType Leaf)) {
    throw 'Project .env file was not found.'
}

$settings = @{}
foreach ($line in Get-Content -LiteralPath $envPath) {
    $trimmed = $line.Trim()
    if ($trimmed -eq '' -or $trimmed.StartsWith('#')) {
        continue
    }
    $separator = $trimmed.IndexOf('=')
    if ($separator -lt 1) {
        continue
    }
    $key = $trimmed.Substring(0, $separator).Trim()
    $value = $trimmed.Substring($separator + 1).Trim()
    if ($value.Length -ge 2 -and
        (($value.StartsWith('"') -and $value.EndsWith('"')) -or
         ($value.StartsWith("'") -and $value.EndsWith("'")))) {
        $value = $value.Substring(1, $value.Length - 2)
    }
    if (-not $settings.ContainsKey($key)) {
        $settings[$key] = $value
    }
}

$dbHost = [string]$settings['DB_HOST']
$dbPort = [string]$settings['DB_PORT']
$dbName = [string]$settings['DB_NAME']
$backupUser = [string]$settings['BACKUP_DB_USER']
$backupPassword = [string]$settings['BACKUP_DB_PASS']
if ([string]::IsNullOrWhiteSpace($dbHost) -or
    $dbPort -notmatch '^\d{1,5}$' -or
    [int]$dbPort -lt 1 -or [int]$dbPort -gt 65535 -or
    $dbName -notmatch '^[A-Za-z0-9_]+$' -or
    [string]::IsNullOrWhiteSpace($backupUser) -or
    [string]::IsNullOrWhiteSpace($backupPassword) -or
    $backupPassword.Contains("`r") -or $backupPassword.Contains("`n")) {
    throw 'Database backup settings are missing or invalid in .env.'
}

$dumpCommand = Get-Command mysqldump.exe -ErrorAction SilentlyContinue
if ($dumpCommand) {
    $dumpPath = $dumpCommand.Source
} elseif (Test-Path -LiteralPath 'C:\xampp\mysql\bin\mysqldump.exe') {
    $dumpPath = 'C:\xampp\mysql\bin\mysqldump.exe'
} else {
    throw 'mysqldump.exe was not found. Add it to PATH or install the MySQL client.'
}
$mysqlCommand = Get-Command mysql.exe -ErrorAction SilentlyContinue
if ($mysqlCommand) {
    $mysqlPath = $mysqlCommand.Source
} elseif (Test-Path -LiteralPath 'C:\xampp\mysql\bin\mysql.exe') {
    $mysqlPath = 'C:\xampp\mysql\bin\mysql.exe'
} else {
    throw 'mysql.exe was not found. Add it to PATH or install the MySQL client.'
}

if (-not (Test-Path -LiteralPath $BackupDirectory -PathType Container)) {
    New-Item -ItemType Directory -Path $BackupDirectory -Force | Out-Null
}
$BackupDirectory = (Resolve-Path -LiteralPath $BackupDirectory).Path
$currentSid = [System.Security.Principal.WindowsIdentity]::GetCurrent().User.Value
$userAce = "*$($currentSid):(OI)(CI)F"
$systemAce = '*S-1-5-18:(OI)(CI)F'
$adminsAce = '*S-1-5-32-544:(OI)(CI)F'
$icaclsPath = Join-Path $env:SystemRoot 'System32\icacls.exe'
$aclOutput = & $icaclsPath $BackupDirectory '/inheritance:r' '/grant:r' $userAce $systemAce $adminsAce 2>&1
if ($LASTEXITCODE -ne 0) {
    throw 'Could not restrict access to the database backup directory.'
}

$logPath = Join-Path $BackupDirectory 'backup.log'
$timestamp = Get-Date -Format 'yyyyMMdd_HHmmss'
$sqlPath = Join-Path $BackupDirectory "rice_moto_$timestamp.sql"
$archivePath = "$sqlPath.gz"
$optionPath = Join-Path $BackupDirectory ("mysql-client-" + [guid]::NewGuid().ToString('N') + '.cnf')

function Write-BackupLog([string]$Message) {
    $entry = '[{0}] {1}' -f (Get-Date -Format 'yyyy-MM-dd HH:mm:ss zzz'), $Message
    Add-Content -LiteralPath $logPath -Value $entry -Encoding UTF8
}

try {
    $escapedPassword = $backupPassword.Replace('\', '\\').Replace('"', '\"')
    $optionFile = @"
[client]
host=$dbHost
port=$dbPort
user=$backupUser
password="$escapedPassword"
default-character-set=utf8mb4
"@
    Set-Content -LiteralPath $optionPath -Value $optionFile -Encoding ASCII

    $capabilityQuery = "SELECT CONCAT((SELECT COUNT(*) FROM information_schema.triggers WHERE trigger_schema='$dbName'), ',', (SELECT COUNT(*) FROM information_schema.routines WHERE routine_schema='$dbName'), ',', (SELECT COUNT(*) FROM information_schema.events WHERE event_schema='$dbName'), ',', (SELECT COUNT(*) FROM information_schema.tables WHERE table_schema='$dbName' AND table_type='BASE TABLE' AND (engine IS NULL OR engine<>'InnoDB')))"
    $capabilityOutput = & $mysqlPath "--defaults-extra-file=$optionPath" '--batch' '--skip-column-names' "--execute=$capabilityQuery" $dbName 2>&1
    $capabilityExitCode = $LASTEXITCODE
    $capabilitySummary = ($capabilityOutput | ForEach-Object { $_.ToString() }) -join ''
    if ($capabilityExitCode -ne 0 -or $capabilitySummary -ne '0,0,0,0') {
        throw 'Backup stopped: database objects or table engines exceed the read-only backup account coverage.'
    }

    $arguments = @(
        "--defaults-extra-file=$optionPath",
        '--single-transaction',
        '--skip-lock-tables',
        '--no-tablespaces',
        '--skip-triggers',
        '--default-character-set=utf8mb4',
        '--hex-blob',
        "--result-file=$sqlPath",
        $dbName
    )
    $dumpOutput = & $dumpPath @arguments 2>&1
    $dumpExitCode = $LASTEXITCODE
    if ($dumpExitCode -ne 0 -or -not (Test-Path -LiteralPath $sqlPath -PathType Leaf)) {
        $detail = ($dumpOutput | ForEach-Object { $_.ToString() }) -join ' '
        throw "mysqldump failed with exit code $dumpExitCode. $detail"
    }

    $uncompressedBytes = (Get-Item -LiteralPath $sqlPath).Length
    $source = [System.IO.File]::OpenRead($sqlPath)
    $target = [System.IO.File]::Create($archivePath)
    try {
        $compressor = [System.IO.Compression.GZipStream]::new(
            $target,
            [System.IO.Compression.CompressionMode]::Compress
        )
        try {
            $source.CopyTo($compressor)
        } finally {
            $compressor.Dispose()
        }
    } finally {
        $source.Dispose()
        $target.Dispose()
    }

    $compressedInput = [System.IO.File]::OpenRead($archivePath)
    try {
        $decompressor = [System.IO.Compression.GZipStream]::new(
            $compressedInput,
            [System.IO.Compression.CompressionMode]::Decompress
        )
        try {
            $buffer = New-Object byte[] 65536
            [long]$verifiedBytes = 0
            while (($read = $decompressor.Read($buffer, 0, $buffer.Length)) -gt 0) {
                $verifiedBytes += $read
            }
        } finally {
            $decompressor.Dispose()
        }
    } finally {
        $compressedInput.Dispose()
    }
    if ($verifiedBytes -ne $uncompressedBytes) {
        throw 'Compressed backup verification failed.'
    }

    Remove-Item -LiteralPath $sqlPath -Force
    Remove-Item -LiteralPath $optionPath -Force
    $optionPath = $null

    $cutoff = (Get-Date).AddDays(-$RetentionDays)
    foreach ($oldBackup in Get-ChildItem -LiteralPath $BackupDirectory -Filter 'rice_moto_*.sql.gz' -File) {
        if ($oldBackup.LastWriteTime -lt $cutoff) {
            Remove-Item -LiteralPath $oldBackup.FullName -Force
        }
    }

    Write-BackupLog "SUCCESS file=$([System.IO.Path]::GetFileName($archivePath)) bytes=$((Get-Item -LiteralPath $archivePath).Length)"
    Write-Output "Database backup verified: $archivePath"
} catch {
    if ($optionPath -and (Test-Path -LiteralPath $optionPath -PathType Leaf)) {
        Remove-Item -LiteralPath $optionPath -Force
    }
    if (Test-Path -LiteralPath $sqlPath -PathType Leaf) {
        Remove-Item -LiteralPath $sqlPath -Force
    }
    if (Test-Path -LiteralPath $archivePath -PathType Leaf) {
        Remove-Item -LiteralPath $archivePath -Force
    }
    Write-BackupLog "FAILED $($_.Exception.Message)"
    throw
}
