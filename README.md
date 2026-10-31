# RailVerse 3D

Interactive 3D platform for exploring India's railway network: a React Three Fiber globe, train and
station search, timetables, routes, journey status and alerts. Every position is labelled by source:
**reported**, **estimated**, **timetable (scheduled)** or **unknown**. Nothing is invented.

| Layer | Stack |
|---|---|
| Frontend | Next.js 16 (App Router, Cache Components), React 19, TypeScript (strict), Three.js / React Three Fiber / Drei, Bootstrap 5 + custom CSS, Zustand, Axios |
| Backend | Laravel 13 (PHP 8.4), Sanctum, queues, scheduler — modular monolith under `app/Domain` |
| Data | MySQL 8.4, Redis 7 |
| Infra | Docker Desktop (Windows) for the backend, nginx; production compose for an Ubuntu VPS |

## Quick start (Windows, PowerShell)

Prerequisites: Docker Desktop (running), Node.js ≥ 20.9, Git. PHP/Composer on the host are optional
(used only to run backend tests natively).

```powershell
cd D:\Railway
.\rv.cmd setup         # env files with generated passwords, images, composer, migrations, seeders, npm install
.\rv.cmd import-data   # downloads + imports the CC0 open railway dataset (~95 MB, about a minute)
.\rv.cmd frontend      # http://localhost:3000   (API: http://127.0.0.1:8080/api/v1)
```

Daily use:

```powershell
.\rv.cmd up | down | status | logs app
.\rv.cmd test          # Laravel tests (in container) + ESLint + TypeScript + Vitest
.\rv.cmd help          # all commands
```

`rv.cmd` runs `rv.ps1` with `-ExecutionPolicy Bypass` for that process only, so no machine policy changes
are needed. Full setup and troubleshooting: [docs/setup-windows.md](docs/setup-windows.md).

## Data sources and integrity

- **Timetables, stations, coordinates**: [datameet/railways](https://github.com/datameet/railways), CC0, collected about 2016.
  Historical data: numbers, times, stops and running days may have changed. Imported locally, never committed.
- **Globe outlines**: Natural Earth (public domain), India point-of-view boundary.
- **Live data**: provider adapters sit behind `RailwayDataProvider`. The RailRadar adapter is built but **disabled**
  until an API key and usage rights are confirmed. Without it no live positions, delays or speeds are shown.
- **Demo provider**: development only, labelled DEMO everywhere, never active when `APP_ENV=production`.

See [docs/railway-data-providers.md](docs/railway-data-providers.md).

## Repository layout

```text
backend/    Laravel API (app/Domain/{Railway,Stations,Trains,Routes,Tracking,Providers,Alerts,Dataset})
frontend/   Next.js app (src/app routes, src/components, src/lib, src/store)
infra/      docker/ (php, frontend images), nginx/, docker-compose.yml (dev), docker-compose.prod.yml, scripts/
docs/       architecture, database, api, providers, setup-windows, deployment, roadmap, production-readiness-report
rv.cmd/ps1  Windows developer helper
```

## Documentation

[Architecture](docs/architecture.md) · [Database](docs/database.md) · [API](docs/api.md) ·
[Data providers](docs/railway-data-providers.md) · [Windows setup](docs/setup-windows.md) ·
[Deployment](docs/deployment.md) · [Roadmap](docs/development-roadmap.md) ·
[Production readiness](docs/production-readiness-report.md)

RailVerse 3D is an independent project and is not affiliated with Indian Railways, CRIS, NTES or IRCTC.
