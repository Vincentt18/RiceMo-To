[CmdletBinding()]
param(
    [string]$PhpPath = 'C:\xampp\php\php.exe',
    [int]$IntervalMinutes = 5,
    [switch]$Remove
)

# Registers (or with -Remove, deletes) the Windows scheduled task "RiceMotoExpireUnpaidOrders",
# which runs scripts\expire-unpaid-orders.php every few minutes so unpaid online orders are
# cancelled and their stock returned even when nobody is using the site (overnight, quiet days).
# Like the backup task it runs as the current user while signed in.
#   powershell -ExecutionPolicy Bypass -File scripts\register-expiry-task.ps1
#   powershell -ExecutionPolicy Bypass -File scripts\register-expiry-task.ps1 -Remove

Set-StrictMode -Version Latest
$ErrorActionPreference = 'Stop'
$taskName = 'RiceMotoExpireUnpaidOrders'

if ($Remove) {
    if (Get-ScheduledTask -TaskName $taskName -ErrorAction SilentlyContinue) {
        Unregister-ScheduledTask -TaskName $taskName -Confirm:$false
        Write-Host "Removed scheduled task $taskName."
    } else {
        Write-Host "Scheduled task $taskName does not exist."
    }
    return
}

if ($IntervalMinutes -lt 1 -or $IntervalMinutes -gt 60) {
    throw 'IntervalMinutes must be between 1 and 60.'
}
if (-not (Test-Path -LiteralPath $PhpPath -PathType Leaf)) {
    throw "PHP was not found at $PhpPath. Pass -PhpPath with the path to php.exe."
}
$script = (Resolve-Path (Join-Path $PSScriptRoot 'expire-unpaid-orders.php')).Path
$projectRoot = (Resolve-Path (Join-Path $PSScriptRoot '..')).Path

$action = New-ScheduledTaskAction -Execute $PhpPath -Argument ('"' + $script + '"') -WorkingDirectory $projectRoot
$trigger = New-ScheduledTaskTrigger -Once -At (Get-Date).AddMinutes(1) `
    -RepetitionInterval (New-TimeSpan -Minutes $IntervalMinutes)
$settings = New-ScheduledTaskSettingsSet -StartWhenAvailable -MultipleInstances IgnoreNew `
    -ExecutionTimeLimit (New-TimeSpan -Minutes 5) -AllowStartIfOnBatteries -DontStopIfGoingOnBatteries

Register-ScheduledTask -TaskName $taskName -Action $action -Trigger $trigger -Settings $settings `
    -Description 'Rice Mo''To: cancels online orders left unpaid for 30 minutes and returns their stock.' `
    -Force | Out-Null
Write-Host "Registered $taskName (every $IntervalMinutes minutes): $PhpPath $script"
