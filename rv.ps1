<#
.SYNOPSIS
  RailVerse 3D developer helper for Windows (PowerShell 5.1+ / Docker Desktop).

.EXAMPLE
  .\rv.cmd setup        # first-time setup (env files, images, database, frontend deps)
  .\rv.cmd up           # start backend stack
  .\rv.cmd frontend     # run Next.js dev server natively (http://localhost:3000)
  .\rv.cmd help
#>
param(
    [Parameter(Position = 0)][string]$Command = 'help',
    [Parameter(Position = 1, ValueFromRemainingArguments = $true)][string[]]$Rest = @()
)

$ErrorActionPreference = 'Stop'
$Root = $PSScriptRoot
$Infra = Join-Path $Root 'infra'
$Backend = Join-Path $Root 'backend'
$Frontend = Join-Path $Root 'frontend'
$ComposeFile = Join-Path $Infra 'docker-compose.yml'
$ComposeEnv = Join-Path $Infra '.env'

function Write-Step([string]$Message) { Write-Host "==> $Message" -ForegroundColor Cyan }

# Simple (non-advanced) functions: flags such as -d are passed through in $args instead of
# being captured as PowerShell common parameters (-d would otherwise bind to -Debug).
function Invoke-Compose {
    & docker compose -f $ComposeFile --env-file $ComposeEnv @args
    if ($LASTEXITCODE -ne 0) { throw "docker compose $($args -join ' ') failed (exit $LASTEXITCODE)" }
}

function Invoke-Artisan {
    Invoke-Compose exec -T app php artisan @args
}

function New-Secret([int]$Length = 32) {
    $bytes = New-Object byte[] $Length
    [System.Security.Cryptography.RandomNumberGenerator]::Create().GetBytes($bytes)
    return ([Convert]::ToBase64String($bytes) -replace '[^A-Za-z0-9]', '').Substring(0, [Math]::Min($Length, 40))
}

function Assert-Docker {
    & docker info --format '{{.ServerVersion}}' *> $null
    if ($LASTEXITCODE -ne 0) { throw 'Docker Desktop is not running. Start Docker Desktop and retry.' }
}

function Initialize-EnvFiles {
    if (-not (Test-Path $ComposeEnv)) {
        Write-Step 'Creating infra/.env with generated passwords'
        $content = (Get-Content (Join-Path $Infra '.env.example') -Raw) `
            -replace 'MYSQL_PASSWORD=.*', "MYSQL_PASSWORD=$(New-Secret)" `
            -replace 'MYSQL_ROOT_PASSWORD=.*', "MYSQL_ROOT_PASSWORD=$(New-Secret)" `
            -replace 'REDIS_PASSWORD=.*', "REDIS_PASSWORD=$(New-Secret)"
        [IO.File]::WriteAllText($ComposeEnv, $content)
    }
    $backendEnv = Join-Path $Backend '.env'
    if (-not (Test-Path $backendEnv)) {
        Write-Step 'Creating backend/.env from .env.example'
        Copy-Item (Join-Path $Backend '.env.example') $backendEnv
    }
    $frontendEnv = Join-Path $Frontend '.env.local'
    if (-not (Test-Path $frontendEnv)) {
        Write-Step 'Creating frontend/.env.local from .env.example'
        Copy-Item (Join-Path $Frontend '.env.example') $frontendEnv
    }
}

switch ($Command) {
    'setup' {
        Assert-Docker
        Initialize-EnvFiles
        Write-Step 'Building images'
        Invoke-Compose build
        Write-Step 'Installing backend dependencies (composer, inside container)'
        Invoke-Compose run --rm --no-deps app composer install --no-interaction
        Write-Step 'Starting stack'
        Invoke-Compose up -d
        if (-not (Select-String -Path (Join-Path $Backend '.env') -Pattern '^APP_KEY=base64:' -Quiet)) {
            Invoke-Artisan key:generate --force
        }
        Write-Step 'Running migrations and seeders'
        Invoke-Artisan migrate --force
        Invoke-Artisan db:seed --force
        Write-Step 'Installing frontend dependencies'
        Push-Location $Frontend; try { npm install } finally { Pop-Location }
        Write-Host ''
        Write-Host 'Setup complete. Next:' -ForegroundColor Green
        Write-Host '  .\rv.cmd import-data   # download + import the CC0 open railway dataset (~100 MB, few minutes)'
        Write-Host '  .\rv.cmd frontend      # start the web app at http://localhost:3000'
    }
    'up' { Assert-Docker; Invoke-Compose up -d; Invoke-Compose ps }
    'down' { Invoke-Compose down }
    'restart' { Invoke-Compose restart }
    'status' { Invoke-Compose ps }
    'rebuild' { Assert-Docker; Invoke-Compose build --pull; Invoke-Compose up -d --force-recreate }
    'logs' {
        if ($Rest.Count -gt 0) { Invoke-Compose logs -f --tail=200 @Rest } else { Invoke-Compose logs -f --tail=200 }
    }
    'migrate' { Invoke-Artisan migrate --force }
    'seed' { Invoke-Artisan db:seed --force }
    'fresh' {
        $answer = Read-Host 'This DROPS all tables in the local database. Type yes to continue'
        if ($answer -eq 'yes') { Invoke-Artisan migrate:fresh --seed --force } else { Write-Host 'Cancelled.' }
    }
    'import-data' {
        Invoke-Artisan railverse:dataset:download
        Invoke-Compose exec -T app php -d memory_limit=3G artisan railverse:dataset:import
    }
    'artisan' { Invoke-Artisan @Rest }
    'composer' { Invoke-Compose exec -T app composer @Rest }
    'shell' { Invoke-Compose exec app sh }
    'test-backend' { Invoke-Compose exec -T app php artisan test }
    'test-frontend' {
        Push-Location $Frontend
        try {
            npm run lint; if ($LASTEXITCODE -ne 0) { throw 'lint failed' }
            npm run typecheck; if ($LASTEXITCODE -ne 0) { throw 'typecheck failed' }
            npm test; if ($LASTEXITCODE -ne 0) { throw 'tests failed' }
        } finally { Pop-Location }
    }
    'test' {
        & $PSCommandPath test-backend
        & $PSCommandPath test-frontend
    }
    'frontend' { Push-Location $Frontend; try { npm run dev } finally { Pop-Location } }
    'build-frontend' { Push-Location $Frontend; try { npm run build } finally { Pop-Location } }
    default {
        Write-Host @'
RailVerse 3D helper  (usage: .\rv.cmd <command>)

  setup           First-time setup: env files, images, composer, migrations, seeders, npm install
  up | down       Start / stop the backend stack (nginx, php-fpm, mysql, redis, queue, scheduler)
  restart         Restart containers
  rebuild         Rebuild images (pulling base images) and recreate containers
  status          Show container status
  logs [service]  Follow logs (all, or app | nginx | queue | scheduler | mysql | redis)
  migrate         Run database migrations
  seed            Run database seeders
  fresh           Drop all tables, re-migrate and seed (asks for confirmation)
  import-data     Download and import the CC0 datameet railway dataset
  artisan ...     Run an artisan command in the app container
  composer ...    Run composer in the app container
  shell           Open a shell in the app container
  test            Run backend + frontend test suites
  test-backend    Run Laravel tests (in container)
  test-frontend   Run ESLint, TypeScript check and Vitest
  frontend        Start the Next.js dev server (native Windows)
  build-frontend  Production build of the frontend
'@
    }
}
