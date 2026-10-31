# RailVerse 3D — agent instructions

## Environment (owner works natively on Windows)
- Windows 11 + PowerShell + Docker Desktop. **No WSL/Ubuntu instructions for local development.** Ubuntu is only the future VPS.
- PHP 8.4 lives at `D:\php84\bin\php.exe`. The PATH `php`/`composer` resolve to XAMPP PHP 8.2, which is too old for Laravel 13 —
  always call `D:\php84\bin\php.exe` (composer: `D:\php84\bin\php.exe C:\ProgramData\ComposerSetup\bin\composer.phar`).
- Backend runs in Docker (`infra/docker-compose.yml`); frontend runs natively (`npm run dev` in `frontend/`).
- Helper: `.\rv.cmd <command>` (see `.\rv.cmd help`). Inside `rv.ps1`, keep `Invoke-Compose`/`Invoke-Artisan` as simple
  (non-advanced) functions: an advanced function would swallow `-d` as `-Debug`.

## Commands
- Backend tests (native, fast): `cd backend; D:\php84\bin\php.exe artisan test --compact`
- Backend tests (container): `.\rv.cmd test-backend`
- Code style: `D:\php84\bin\php.exe vendor\bin\pint` (in `backend/`)
- Frontend: `npm run lint`, `npm run typecheck`, `npm test`, `npm run build` (in `frontend/`)

## Non-negotiable data-integrity rules
- Never invent positions, speeds, delays, platforms, arrival times or train counts.
- Every position has a `LocationType` (`reported` / `estimated` / `scheduled` / `unknown`), a provider and a timestamp.
  Estimated/scheduled positions must never be described as GPS or live.
- `expected_arrival` only exists when a provider reported a delay (scheduled + delay).
- The demo provider is development-only and must always be labelled DEMO.
- Test fixtures use obviously fake data (names "Test …", station codes starting `T`, train numbers starting `9`).
- The open dataset contains pass-through timing points (`halt_minutes = 0`): use them for geometry/interpolation,
  but passenger-facing lists use halts only (`TrainRoute::scopeHalting`).

## Safety
- `tests/TestCase.php` refuses to run unless the DB is in-memory SQLite; phpunit.xml forces this via `<env>` **and**
  `<server>` (Laravel reads `$_SERVER` first; Docker env vars would otherwise win and RefreshDatabase would wipe MySQL).
- Never commit `.env*` (except `*.example`), datasets (`backend/storage/app/private/datasets`) or credentials.
- Do not deploy, buy domains or change DNS without explicit approval from the owner.

## Next.js 16 notes
- `cacheComponents` is on: runtime data (`params`, `searchParams`, uncached fetch, `usePathname`) must be read inside
  `<Suspense>`. Reference data uses `'use cache'` + `cacheLife` in `src/lib/api/server.ts`.
- Bundled docs: `frontend/node_modules/next/dist/docs/`.
