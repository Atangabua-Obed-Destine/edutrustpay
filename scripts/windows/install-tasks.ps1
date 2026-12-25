<#
Registers the background jobs for this machine in Windows Task Scheduler, under
the folder \EdutrustPay. Safe to run again: it replaces its own tasks.

  .\install-tasks.ps1                                  the console only
  .\install-tasks.ps1 -Schools C:\xampp\htdocs\pax     a school's reporting only
  .\install-tasks.ps1 -Console -Schools a,b            both, on a test machine

For a school this deliberately runs only the EdutrustPay commands, never
`schedule:run`. A school's scheduler also sends fee reminders to parents and
applies fines, which must not start because reporting was set up.

Tasks run while this user is signed in, and catch up if the machine was off.
A machine that has just started may run one before its database is up. So a daily
task that fails is tried again every 15 minutes, three times, and a school's
tasks run a second time at midday; a month that has not changed is not sent twice.

Each school also sends the month in progress (--to-date) where its system knows
how: edutrustshsm does, paxhitestbed does not. After updating a school's system,
run this again.

Every folder given with -Schools is looked at first. If one holds no school
system with the EdutrustPay commands, this stops there and changes nothing: the
tasks would fail every night and nobody at the school would be told.
#>
param(
    [switch]$Console,
    [string[]]$Schools = @(),
    [string]$ConsolePath = (Resolve-Path "$PSScriptRoot\..\..").Path,
    [string]$Php = 'C:\xampp\php\php.exe'
)

$ErrorActionPreference = 'Stop'
$runner = Join-Path $PSScriptRoot 'run-hidden.vbs'
$folder = '\EdutrustPay\'

if (-not $Console -and $Schools.Count -eq 0) { $Console = $true }

# $Tries is how often the command is run until it succeeds, 15 minutes apart
# (run-hidden.vbs does the waiting). Windows' own restart covers only a task that
# could not be started: a command that started and failed counts as done.
function Add-Task([string]$Name, [string]$App, [string]$Command, $Trigger, [int]$Tries = 1) {
    $action = New-ScheduledTaskAction -Execute 'wscript.exe' `
        -Argument "//B `"$runner`" `"$App`" `"$Php`" `"$Command`" $Tries 15"
    $settings = New-ScheduledTaskSettingsSet -StartWhenAvailable -AllowStartIfOnBatteries `
        -DontStopIfGoingOnBatteries -MultipleInstances IgnoreNew `
        -RestartCount 3 -RestartInterval (New-TimeSpan -Minutes 15) `
        -ExecutionTimeLimit (New-TimeSpan -Minutes (30 + 45 * ($Tries - 1)))
    Register-ScheduledTask -TaskName $Name -TaskPath $folder -Action $action -Trigger $Trigger `
        -Settings $settings -Force | Out-Null
    Write-Output "  $Name  ->  $Command"
}

function Every([int]$Minutes) {
    New-ScheduledTaskTrigger -Once -At (Get-Date) -RepetitionInterval (New-TimeSpan -Minutes $Minutes) `
        -RepetitionDuration (New-TimeSpan -Days 3650)
}

# One start a day for each time given.
function Daily([string[]]$At) {
    $At | ForEach-Object { New-ScheduledTaskTrigger -Daily -At $_ }
}

# The file of a school's own system that holds this command, or nothing.
function Read-Command([string]$App, [string]$Command) {
    $files = Get-ChildItem -Path (Join-Path $App 'app\Console\Commands') -Filter '*.php' -ErrorAction SilentlyContinue
    foreach ($file in $files) {
        $text = Get-Content -Path $file.FullName -Raw
        if ($text -match "signature\s*=\s*['`"]\s*$([regex]::Escape($Command))[\s'`"]") { return $text }
    }
}

# Whether a school's own system has this option on this command, read from the
# command itself. An option it does not have would make the whole command fail.
function Test-Option([string]$App, [string]$Command, [string]$Option) {
    return (Read-Command $App $Command) -match "\{\s*$([regex]::Escape($Option))[\s:=}]"
}

# The whole path of a school's system, or a stop: a folder mistyped here would
# leave a school that never sends.
function Resolve-School([string]$App) {
    $path = (Resolve-Path -LiteralPath $App -ErrorAction SilentlyContinue).Path
    if (-not $path -or -not (Test-Path -LiteralPath (Join-Path $path 'artisan') -PathType Leaf)) {
        throw "No school system in $App. Give the folder that holds the file 'artisan'. Nothing was changed."
    }
    if (-not (Read-Command $path 'edutrustpay:report')) {
        throw "The system in $App does not have the EdutrustPay commands. Nothing was changed."
    }
    return $path
}

# The command with the last three months, and the month in progress where it can.
function Months([string]$App, [string]$Command) {
    if (Test-Option $App $Command '--to-date') { "$Command --months=3 --to-date" } else { "$Command --months=3" }
}

# All of them before the first task is made. Started with "powershell -File",
# a list "a,b" arrives as one text.
$found = @($Schools | ForEach-Object { $_ -split ',' } | Where-Object { $_.Trim() } | ForEach-Object { Resolve-School $_.Trim() })

if ($Console) {
    Write-Output "Console: $ConsolePath"
    Add-Task 'Console background work' $ConsolePath 'schedule:run' (Every 1)
    Add-Task 'Console silence check' $ConsolePath 'edutrustpay:sweep' (Daily '07:00') 4
}

foreach ($school in $found) {
    $label = Split-Path $school -Leaf
    Write-Output "School: $school"
    Add-Task "$label report" $school (Months $school 'edutrustpay:report') (Daily '03:00', '12:30') 4
    Add-Task "$label daybook" $school (Months $school 'edutrustpay:daybook') (Daily '03:15', '12:45') 4
    Add-Task "$label budget sheet" $school (Months $school 'edutrustpay:budget-sheet') (Daily '03:30', '13:00') 4
    Add-Task "$label deliver" $school 'edutrustpay:flush' (Every 60)
    Add-Task "$label heartbeat" $school 'edutrustpay:heartbeat' (Daily '05:30', '13:15') 4
}
