[CmdletBinding()]
param(
    [Parameter(Position = 0, Mandatory = $true)]
    [ValidateSet('up', 'down', 'restart', 'ps', 'logs', 'shell', 'artisan', 'composer', 'test', 'analyse', 'format', 'fresh', 'migrate', 'seed')]
    [string]$Command,

    [Parameter(Position = 1, ValueFromRemainingArguments = $true)]
    [string[]]$Arguments
)

$ErrorActionPreference = 'Stop'
Set-Location -LiteralPath (Split-Path -Parent $PSScriptRoot)

if ($null -eq $Arguments) {
    $Arguments = @()
}

function Invoke-Compose {
    param([string[]]$ComposeArgs)

    & docker compose @ComposeArgs
    if ($LASTEXITCODE -ne 0) {
        exit $LASTEXITCODE
    }
}

function Invoke-App {
    param([string[]]$AppArgs)

    Invoke-Compose (@('exec', 'app') + $AppArgs)
}

switch ($Command) {
    'up' { Invoke-Compose @('up', '-d', '--build') }
    'down' { Invoke-Compose (@('down') + $Arguments) }
    'restart' { Invoke-Compose (@('restart') + $Arguments) }
    'ps' { Invoke-Compose @('ps', '-a') }
    'logs' {
        if ($Arguments.Count -gt 0) {
            Invoke-Compose (@('logs', '-f') + $Arguments)
        }
        else {
            Invoke-Compose @('logs', '-f')
        }
    }
    'shell' { Invoke-App @('sh') }
    'artisan' { Invoke-App (@('php', 'artisan') + $Arguments) }
    'composer' { Invoke-App (@('composer') + $Arguments) }
    'test' { Invoke-App @('composer', 'test') }
    'analyse' { Invoke-App @('composer', 'analyse') }
    'format' { Invoke-App @('composer', 'format') }
    'fresh' { Invoke-App @('php', 'artisan', 'migrate:fresh', '--seed') }
    'migrate' { Invoke-App @('php', 'artisan', 'migrate') }
    'seed' { Invoke-App @('php', 'artisan', 'db:seed') }
}
