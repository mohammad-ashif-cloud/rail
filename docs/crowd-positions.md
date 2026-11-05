# Passenger-shared positions (Phase 4)

Passengers who track a journey on the On-board page (website or Android app) can choose to share their phone's
position, so other users see where the train is. Owner decisions (2026-11-05): anyone may share, anonymously; a
single phone's position is shown, labelled; raw points are deleted after one hour.

## What the passenger agrees to

- **Off by default, per journey.** The switch "Share this train's position with other passengers" on the On-board
  page. Turning it on creates a new random token (`crypto.randomUUID()`), stored only in the journey pack on the
  phone. Turning it off forgets the token.
- **Sent** (about every 30 s, only while GPS tracking runs and the phone is online; nothing is queued offline):
  train number, journey date, token, latitude, longitude, accuracy, speed, fix time, and Android's mock-location flag.
- **Not sent:** name, account, contacts, device identifiers.
- The On-board privacy line changes from "Your position stays on this device" to say the passenger chose to share.

## Server (`app/Domain/Crowd`)

`POST /api/v1/trains/{number}/crowd-samples` (`throttle:crowd`, per visitor) always answers `202` with
`{accepted, reason}`, so the phone can tell its user why a point was not used.

A point is used only if all checks pass (`CrowdSampleService`, thresholds in `config/railverse.php` `crowd`):

| Check | Reason when it fails |
|---|---|
| Not from a mock-location app (Android flag) | `simulated_location` |
| Fix at most 2 min old, not from the future | `stale_fix` |
| Accuracy within 200 m | `inaccurate_fix` |
| The journey is running now (same phase logic as the live status) | `journey_not_running` |
| Within 12 km (+ accuracy) of the route (straight lines between stations) | `off_route` |
| Not more than 60 min ahead of the timetable at that point (trains are rarely early; usually another train) | `ahead_of_timetable` |
| Same phone: at most one point per 15 s | `too_frequent` |
| Same phone: implied speed along the route at most 200 km/h (2 km GPS slack) | `implausible_speed` |

Stored per point (`crowd_samples`): journey, `contributor` = HMAC-SHA256 of the token keyed with the app key and the
journey id, rounded coordinates, accuracy, speed, distance along the route, fix time, receive time. **No IP address,
account or device id** (a test asserts the columns). Points older than an hour are deleted every 10 minutes
(`railverse:crowd:prune` in `routes/console.php`).

## How it is shown

`CrowdPositionService`: for each journey, each phone's latest point from the last 5 minutes; the train is placed at
the **median** of those along the route (one wrong phone cannot move it); speed is the median of the phones' speeds.

- Live status (`/trains/{n}/live`, current journeys): when the passengers' position is newer than the provider's
  (or the provider has no reported position), `location` becomes `type: reported`, `basis: passengers`,
  `contributors: N`, label "Reported by 1 passenger's phone" / "Reported by N passengers' phones", plus a note that it
  is not an official report. Delay, stations, timeline and provider stay as they were: nothing is derived from
  passenger GPS. Speed is filled in only when the provider gave none.
- Radar (`/radar/trains`): rows get `position_basis` (`provider` / `passengers`), `passenger_count` and
  `position_reported_at`; journeys only passengers report appear too (no delay, no next station).
- Website: the location badge reads "Passengers' GPS · N"; the radar panel shows "Data: Passengers' GPS (N phones)".

## Known limits

- Two trains on the same line close together cannot be told apart by position alone; the timetable check rejects
  trains far ahead, not one a few minutes behind.
- A browser cannot detect fake GPS; the Android app rejects mock locations.
- The route is straight lines between stations (12 km tolerance), so a parallel line very close by can pass the
  route check.
- Verified end to end on the emulator (2026-11-05): app → server (accepted, anonymised) → radar row with
  `position_basis: passengers`.
