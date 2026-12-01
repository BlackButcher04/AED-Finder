# Android client — handoff

Everything a fresh session needs to start the mobile client. The server and
portal are finished and deployed; this is the only remaining subsystem.

- Repo: `github.com/BlackButcher04/AED-Finder`, current tag **v1.0.1**
- Live server: `/var/www/aedfinder` on Debian, portal on port 50505, behind a
  Cloudflare tunnel
- Read alongside `docs/BUILD_PLAN.md` §6 (mobile plan) and
  `docs/SERVER_SETUP.md` (how the API got where it is)

---

## 1. What to build

From BUILD_PLAN §6, unchanged:

| Item | Decision |
|---|---|
| Language | **Java** (open question: has the group moved to Kotlin?) |
| UI | XML layouts, no Compose |
| `minSdk` | 24 |
| Location | `android.location.LocationManager` — **no Google Play Services**, so it works on an emulator without GMS and on any device |
| Networking | `HttpURLConnection` or `OkHttp`; no Retrofit required |
| Auth | bearer token in `SharedPreferences` (issued by `/api/auth/login`) |
| Distance | **never computed on the client** — the server returns `distance_km` |
| Order of work | manual-location fallback **first**, then the GPS path (BUILD_PLAN §6: a failed GPS fix must not kill the demo) |

Four screens: **Home / SOS → Confirm → Result → Nearby list**.

---

## 2. API contract (as implemented, verified by 43 tests)

Base path prefix is the server root. All responses are JSON.

**Error envelope — every failure uses this, branch on `code`, never on text:**

```json
{"error": {"code": "INVALID_COORDINATE", "message": "..."}}
```

| HTTP | Codes |
|---|---|
| 400 | `MALFORMED_JSON` |
| 401 | `UNAUTHORIZED`, `INVALID_CREDENTIALS` |
| 403 | `FORBIDDEN`, `ACCOUNT_INACTIVE` |
| 404 | `NOT_FOUND` |
| 409 | `EMAIL_TAKEN`, `PHONE_TAKEN` |
| 422 | `INVALID_COORDINATE`, `ACCURACY_TOO_LOW`, `INVALID_INCIDENT_TYPE`, `REPORTER_REQUIRED`, `INVALID_NAME`, `INVALID_EMAIL`, `INVALID_PHONE`, `WEAK_PASSWORD` |
| 429 | `RATE_LIMITED` |
| 500 | `SERVER_ERROR` |

### Bootstrapping — fetch this once, cache it

```
GET /api/bootstrap
```
```json
{"config": {"app.name": "AEDFinder", "api.base_url": "...", "api.timeout_ms": 8000,
            "map.tile_url": "...", "map.attribution": "...",
            "map.default_lat": "6.4631", "map.default_lng": "100.5064",
            "map.default_zoom": 16, "notify.emergency_number": "999"},
 "server_time": "2026-11-30T14:46:21+00:00"}
```

Only `is_public = 1` rows appear — no secret can leak through this route.
**Note:** `api.base_url` currently reads `https://aedfinder.example`, a
placeholder. Set it to the real public URL on the portal's Settings page, or
the app will fetch its own base URL from a value that points nowhere.

### Auth

```
POST /api/auth/register   {"full_name","email","phone_number","password","device_label"?}
POST /api/auth/login      {"email","password"}
→ 201 / 200  {"user": {...}, "token": "<64 hex>", "expires_at": "YYYY-MM-DD HH:MM:SS"}
POST /api/auth/logout     header: Authorization: Bearer <token>  → {"revoked": true}
```

Password minimum is 8 characters. Registration returns a token immediately —
the app does not need a second round trip before the first SOS.

### AED lookup

```
GET /api/aed/nearest?lat=..&lng=..&limit=3     (UC_03, no alert created)
GET /api/aed/search?lat=..&lng=..&q=library    (UC_01, keyword + proximity)
```
```json
{"count": 3, "aed": [
  {"aed_id": 1, "location_name": "Main Library", "building_name": "...",
   "building_floor": "Ground floor · Main entrance",
   "operational_status": "AVAILABLE",
   "latitude": "6.46310000", "longitude": "100.50640000", "distance_km": 0}
]}
```

Coordinates and `distance_km` arrive as **strings** (PDO) — parse them.
`operational_status` is `AVAILABLE | IN_USE | MAINT`; maintenance units are
never returned by `nearest`. Retired units (`is_active = 0`) are excluded.

### SOS

```
POST /api/alerts
{"latitude": 6.4631, "longitude": 100.5064, "accuracy_m": 12,
 "incident_type": "CARDIAC_ARREST", "reporter_phone": "+60123456789",
 "nearest_aed_id": 1}          // optional; server resolves it when omitted
```
```json
{"alert_id": 7, "alert_ref": "ALT-2026-0007", "status": "PENDING",
 "incident_type": "CARDIAC_ARREST", "hospital_id": 1,
 "checkin_time": "2026-11-30T09:54:01+00:00",
 "nearest_aed": { ...same shape as above... },
 "nearest_aed_candidates": [ ... up to 3 ... ],
 "aed_lookup_performed": true}
```

Rules the server enforces, and the app should pre-empt:
- `incident_type` ∈ `CARDIAC_ARREST | UNRESPONSIVE | MEDICAL_EMERGENCY | UNDETERMINED`
  (defaults to `UNDETERMINED` when absent)
- `(0,0)` is rejected as a failed fix
- `accuracy_m` worse than `api.min_accuracy_m` (100 m) → `ACCURACY_TOO_LOW`
- a guest may report with only `reporter_phone`; a bearer token also counts
- at most `api.alert_rate_limit_min` (3) posts per phone in 10 minutes → 429

`Authorization: Bearer <token>` is optional on POST /api/alerts.

### Polling an alert

```
GET /api/alerts/{id}    Authorization: Bearer <token>
→ {"alert": { ...v_alert_board row, including latest_dispatch_status, ambulance_unit... }}
```
A reporter may read only their own alert; STAFF and ADMIN may read any.
Without a token: 401.

---

## 3. Where to point the app

| Target | Base URL |
|---|---|
| Android emulator (host machine) | `http://10.0.2.2:50505` |
| Physical device on Tailscale | `http://100.104.165.107:50505` |
| Physical device anywhere | the Cloudflare tunnel URL (see warning) |

**Warning:** the current tunnel is a *quick tunnel* — the hostname changes
whenever `cloudflared` restarts. For anything QR-coded, use a named tunnel on
the group's domain, or pin the process.

Plain HTTP is fine for both local targets; the tunnel terminates TLS at the
edge. If the app is tested against `https://…trycloudflare.com`, nothing
special is needed.

---

## 4. Build environment on this machine

| Thing | Location / version |
|---|---|
| Android SDK | `C:\Users\HP\AppData\Local\Android\Sdk` |
| Platforms | `android-37.0` |
| Build tools | `36.0.0` |
| Emulator + system image | present (`android-37.0`) |
| JDK | 21.0.13 |
| Gradle | 9.6 cached at `~/.gradle/wrapper/dists` — **not on PATH**, use `gradlew` |
| Android Studio | AI-262 at `C:\Program Files\Android\Android Studio` |

Scaffold into a new top-level `android/` directory and add
`android/.gradle/`, `android/app/build/`, `android/local.properties` to
`.gitignore` before the first commit.

---

## 5. Seeded data to test against

Accounts (passwords are set per-deployment; on the current server they are
`Admin#2026` / `Staff#2026` / `Public#2026`):

| Email | Role |
|---|---|
| `admin@aedfinder.local` | ADMIN |
| `staff@aedfinder.local` | STAFF, scoped to UUM Health Centre |
| `public@aedfinder.local` | PUBLIC — API only, refused by the portal |

6 AEDs around UUM (campus centre ≈ `6.4631, 100.5064`), 6 seeded alerts.
The board starts with 1 PENDING, 2 ACTIVE, 3 CLOSED.

---

## 6. Open decisions to settle first

1. **Java + XML** (BUILD_PLAN) or has the group moved to Kotlin? Everything
   below assumes Java.
2. **Package name** — propose `my.uum.aedfinder` or `com.blackbutcher.aedfinder`.
3. **Offline queue** — BUILD_PLAN E1 says retry every 5 s and offer a
   one-tap 999 dial. Implement, or defer?
4. **Map in the app** — the portal draws a Leaflet map from `map.tile_url`.
   The app could do the same with the same config, or show a static map image
   and a distance list. BUILD_PLAN leaves this open.

---

## 7. Suggested first steps

1. Read `docs/BUILD_PLAN.md` §6 and this file.
2. Confirm decisions in §6, then scaffold `android/` (Gradle 9.6 wrapper,
   `compileSdk 37`, `minSdk 24`, `targetSdk 34`).
3. Build the **manual-location fallback** screen first and prove it can POST
   an alert to `10.0.2.2:50505` — that is the demo's safety net.
4. Add the GPS path with `LocationManager` behind the same interface.
5. Wire register/login + token storage, then polling for dispatch status.
6. Verify against the live API with the same data the smoke suite uses.
