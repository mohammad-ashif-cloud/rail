# Windows development setup

Native Windows 10/11 with PowerShell and Docker Desktop. No WSL or Ubuntu commands are needed.
(Docker Desktop uses its own internal Linux VM for containers; you never interact with it.)

## Verified environment (2026-10-31)

| Tool | Version | Notes |
|---|---|---|
| Windows | 11 Home 10.0.26200 | |
| Git | 2.55 | |
| Node.js / npm | 22.23 / 10.8 | Next.js 16 needs Node ≥ 20.9 |
| Docker Desktop | 29.7 / Compose v5.4 | Must be running before `rv.cmd` commands |
| PHP | 8.4.25 at `D:\php84\bin\php.exe` | Optional (native backend tests). `php` on PATH is XAMPP 8.2, too old for Laravel 13 |
| Composer | 2.8.7 | Run it with PHP 8.4: `D:\php84\bin\php.exe C:\ProgramData\ComposerSetup\bin\composer.phar …` |

Missing tools can be installed with winget, for example `winget install OpenJS.NodeJS.LTS`,
`winget install Docker.DockerDesktop` or `winget install Git.Git`.

## First run

```powershell
cd D:\Railway
.\rv.cmd setup
.\rv.cmd import-data
.\rv.cmd frontend
```

`setup` does the following:
1. Creates `infra/.env` (random MySQL/Redis passwords), `backend/.env` and `frontend/.env.local` from the examples.
2. Builds the PHP image and runs `composer install` inside the container (vendor lives in a Docker volume).
3. Starts nginx, php-fpm, MySQL, Redis, the queue worker and the scheduler.
4. Generates the app key, runs migrations and seeds the provider registry.
5. Runs `npm install` for the frontend.

URLs: frontend http://localhost:3000, API http://127.0.0.1:8080/api/v1 (health: `/api/v1/health`).
Only nginx is published, on `127.0.0.1:8080`. MySQL and Redis have no host ports.

## Commands (`.\rv.cmd <command>`)

| Command | What it does |
|---|---|
| `up` / `down` / `restart` / `status` | Manage the backend stack |
| `rebuild` | Pull base images, rebuild, recreate containers |
| `logs [service]` | Follow logs (`app`, `nginx`, `queue`, `scheduler`, `mysql`, `redis`) |
| `migrate` / `seed` | Run migrations / seeders |
| `fresh` | Drop all tables, migrate and seed (asks for confirmation) |
| `import-data` | Download and import the CC0 dataset |
| `artisan …` / `composer …` / `shell` | Run tools inside the app container |
| `test` | Backend tests (container), then ESLint, TypeScript and Vitest |
| `test-backend` / `test-frontend` | One side only |
| `frontend` / `build-frontend` | `npm run dev` / `npm run build` |

Native backend tests (fast, in-memory SQLite):

```powershell
cd D:\Railway\backend
D:\php84\bin\php.exe artisan test --compact
```

## Demo data in development

`backend/.env` has `RAILVERSE_DEMO_PROVIDER=true` for local development. The scheduler then refreshes about
400 timetable projections every minute so the radar has markers. Every marker is labelled **DEMO**. Set it to
`false` to see exactly what production shows without a live provider (network and stations only).

## Troubleshooting

**Docker Desktop not running.** `rv.cmd` stops with a clear message. Start Docker Desktop and wait for "Engine running".

**`rv.ps1` blocked by execution policy.** Use `rv.cmd`, which runs the script with `-ExecutionPolicy Bypass` for that
process only. Or opt in for your user: `Set-ExecutionPolicy -Scope CurrentUser RemoteSigned`.

**Intermittent "connection refused" / `Address already in use` to 127.0.0.1:8080 or :3000, or failing downloads.**
On this machine Windows ran out of ephemeral TCP ports. About 10,000–15,000 sockets were stuck in `TIME_WAIT`,
almost all DNS-over-TCP connections to the router (`192.168.1.1:53`), and the cause was outside this project
(the count stayed the same with the RailVerse stack stopped). Check with:

```powershell
(netstat -ano -p tcp | Select-String "TIME_WAIT").Count
netstat -ano -p tcp | Select-String ":53\s+TIME_WAIT" | Measure-Object
```

Above about 5,000 means trouble.

Status on 2026-10-31: a Windows restart cleared it. Afterwards there were only 13–52 TIME_WAIT sockets, and every
download and build worked. DNS-over-TCP to the router still appears in small bursts (about 30) while Docker builds.
Plain Windows lookups use UDP, so the Docker/WSL VM's DNS path is the likely source, although the exact process is
unproven. The full diagnostics are in `production-readiness-report.md` §3.

Options, from least to most invasive. Each Administrator change, with its risk and rollback, is listed in the report:
1. Restart Windows (proven to clear it), or restart the `SharedAccess` service and Docker Desktop.
2. As Administrator, shorten TIME_WAIT: registry `HKLM\SYSTEM\CurrentControlSet\Services\Tcpip\Parameters\TcpTimedWaitDelay = 30` (DWORD), then reboot.
3. Switch the Wi-Fi adapter's DNS to a public resolver, to take the router out of the path.
4. As Administrator, widen the dynamic port range: `netsh int ipv4 set dynamicport tcp start=20000 num=45535`.

**Slow API responses.** `vendor/` is in a Docker volume for speed. If you change `composer.json`, run
`.\rv.cmd composer install`, and also run composer on the host if you want the IDE and native tests updated.

**Running tests inside Docker is safe.** `phpunit.xml` forces in-memory SQLite (as both env and server vars), and
`tests/TestCase.php` refuses to run against any other database.
