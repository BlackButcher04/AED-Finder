# Implementation notes — decisions, defects found, and open items

Everything here was found by running the code, not by reading it. Each
entry states the symptom, the cause, the fix, and how it was verified, so
the same reasoning can go into the report's "testing" section.

---

## 1. The append-only audit trail did not work

**This is a defect in `docs/BUILD_PLAN.md §3`, not in the code.**

The plan prescribes:

```sql
GRANT SELECT, INSERT, UPDATE, DELETE ON aedfinder.* TO 'aed_app'@'127.0.0.1';
GRANT SELECT, INSERT ON aedfinder.AUDIT_TRAIL TO 'aed_app'@'127.0.0.1';
REVOKE UPDATE, DELETE ON aedfinder.AUDIT_TRAIL FROM 'aed_app'@'127.0.0.1';
```

That sequence reads like least privilege and does nothing. MySQL and
MariaDB combine privileges **additively across scope levels**: a
table-level `REVOKE` can only remove a table-level grant, and none was
ever made. The application account keeps `UPDATE` and `DELETE` on
`AUDIT_TRAIL`.

**Verified, before the fix** (MariaDB 11.4.13, connecting as `aed_app`):

```
UPDATE AUDIT_TRAIL SET action_details='tampered' WHERE audit_id=1;  -> succeeded
DELETE FROM AUDIT_TRAIL WHERE audit_id=1;                            -> succeeded
```

The row was genuinely deleted. A demo would have shown an "append-only"
trail that an examiner could delete from.

**Fix** — `db/grants.sql`: never grant on `aedfinder.*`. Grant per table,
and give `AUDIT_TRAIL` only `SELECT, INSERT`.

**Second lock** — `db/schema.sql` §11 adds `BEFORE UPDATE` and
`BEFORE DELETE` triggers on `AUDIT_TRAIL` that raise `SQLSTATE 45000`, so
a root session cannot quietly rewrite history either.

**Verified, after the fix:**

```
aed_app UPDATE  -> ERROR 1142 (42000): UPDATE command denied
aed_app DELETE  -> ERROR 1142 (42000): DELETE command denied
root    UPDATE  -> ERROR 1644 (45000): AUDIT_TRAIL is append-only
root    DELETE  -> ERROR 1644 (45000): AUDIT_TRAIL is append-only
aed_app INSERT  -> succeeded
```

For the report, screenshot both layers: the privilege denial proves the
grant, and the trigger denial proves the rule survives a privileged
mistake. Only the second one is still true if someone re-grants by
accident.

Also note: MariaDB reverse-resolves a loopback TCP connection to
`localhost`, so `'aed_app'@'127.0.0.1'` alone produces "Access denied"
that looks exactly like a wrong password. `db/grants.sql` creates both
identities.

---

## 2. An administrator could not record a dispatch

**Symptom:** `POST /portal/alerts/{id}/dispatch` returned 500 while
logged in as `admin@aedfinder.local`.

**Cause:** `DISPATCH_LOG.handled_by_staff_id` is a foreign key to
`HOSPITAL_STAFF(user_id)`. The router passed the session user's id
regardless of role, and an administrator has no `HOSPITAL_STAFF` row:

```
ERROR 1452 (23000): Cannot add or update a child row: a foreign key
constraint fails (`aedfinder`.`dispatch_log`, fk_dispatch_staff)
```

The `INSERT` failed, the transaction rolled back, and the dispatch was
lost — not a cosmetic error.

**Fix** (`src/Portal/Router.php`): write `handled_by_staff_id` only when
the actor's role is `STAFF`, otherwise `NULL`. The actor is not lost: the
`AUDIT_TRAIL` row records which account saved the dispatch.

**Rejected alternative:** widening the FK to `SYSTEM_USER`. That would
let any user be recorded as "handling staff" and would misstate the ERD.

---

## 3. `chmod 0600` is not enforceable on Windows

**Symptom:** every secret read threw "must be mode 0600".

**Cause:** PHP on Windows reports `0666` for any file regardless of
`chmod()`. The security check was correct for Debian and rejected a
perfectly private file on the workstation.

**Fix** (`src/Config/SystemConfig.php`): keep the POSIX check on
non-Windows platforms, and add a **portable** rule that runs everywhere —
the key file must not be inside the document root. That is a real
control (a key fetchable over HTTP is not a secret), and it is testable
on both platforms.

---

## 4. Seed text was double-encoded

**Symptom:** `Ground floor Â· Main entrance`, `Â© OpenStreetMap`.

**Cause:** seeding with `Get-Content -Raw db/seed.sql | mariadb` routes the
file through PowerShell's string pipeline, which re-encodes the UTF-8
bytes.

**Fix:** `mariadb --default-character-set=utf8mb4 -e "source db/seed.sql"`.
Documented in `docs/DEV_SETUP.md §3` because it will happen again.

---

## 5. Portal redirect produced `/portal//portal/alerts`

**Symptom:** after login, `Location: http://127.0.0.1:8080/portal//portal/alerts`.

**Cause:** the base path was `dirname($_SERVER['SCRIPT_NAME'])`. Apache
rewrites to `/index.php`, so that is `''`; PHP's built-in server instead
reports the *request* path (`/portal/login`), so the base became
`/portal` and URLs doubled.

**Fix** (`public/index.php`): only derive the base from `SCRIPT_NAME`
when it actually ends in `.php`; otherwise the app is at the root.

---

## 6. The admin navigation was missing

**Symptom:** signed in as ADMIN, the sidebar showed only "Alert board"
and "AED registry"; the Audit and Settings links never appeared, even
though those pages loaded.

**Cause:** `View::page()` extracted template data only for the page body
and then required the layout with none of it in scope. `layout.php` saw
`$user === null` and hid the admin links.

**Fix:** extract the data for the layout too. This also fixed flash
messages, which were silently dropped for the same reason.

Worth noting because it is the classic template-layout bug: the page
renders, so nothing looks broken, and the missing authorisation-aware UI
is the only symptom.

---

## 7. Portal forms were invisible to the request parser

**Symptom:** every portal `POST` behaved as if the form were empty.

**Cause:** `Request::fromGlobals()` parsed `php://input` as JSON only,
which is right for the API and wrong for an HTML form.

**Fix:** branch on `Content-Type`. `application/x-www-form-urlencoded`
and `multipart/form-data` come from `$_POST`; everything else is parsed
as JSON. One front controller, two content types, one parser.

---

## 8. Dotted settings keys cannot be form field names

PHP rewrites `.` and space in incoming form field names to `_`, so
`cfg[aed.source_mode]` arrives as `aed_source_mode` and matches no config
row — a silent no-op on every save.

**Fix:** the Settings page names fields positionally
(`cfg_keys[n]` / `cfg_fields[n]`) and the router zips the two arrays. Keys
travel as *values*, which are not rewritten. The router also refuses any
key that is not already in `SYSTEM_CONFIG`, so the form cannot invent a
setting.

---

## 9. Two accessibility defects in the palette

The build plan asks for the pending-badge contrast to be verified.
`tools/contrast-check.php` measures every text pair used in the portal.

| Pair | Before | After |
|---|---|---|
| White on `#DC2626` | **4.83:1** — passes AA (the plan estimated ~4.5) | unchanged |
| Pending badge text on `#FEF2F2` | `#DC2626` on tint — borderline | `#B91C1C` → **5.91:1** |
| Input border `#E2E8F0` on white | **1.23:1 — fails** WCAG 1.4.11 (needs 3:1) | `#64748B` → **4.76:1** |

The input border was the real defect: at 1.23:1 the field boundary is
invisible to anyone with reduced contrast sensitivity. `--border` stays
light for decorative card edges, and `--border-control` is used for
anything a user is expected to perceive as a control.

Status is never conveyed by colour alone — every badge pairs a coloured
dot with a text label.

---

## 10. A successful `file://` fetch looked like a failure

**Symptom:** the sync job reported "Upstream request failed" with `HTTP 0`
in the log while reading a local fixture.

**Cause:** the 2xx gate applied to every scheme, but a `file://` transfer
has no HTTP status at all.

**Fix:** gate on status only for `http(s)`, and restrict the scheme to
`http`, `https` and `file`. `file` exists so the sync path can be tested
without standing up an upstream.

---

## 11. `aed.external.sync_interval_min` was decorative

The plan wires the sync to a systemd timer, but systemd cannot read the
database, so a fixed timer would ignore the setting entirely.

**Fix:** the timer fires on a fixed five-minute tick, and
`bin/aed-sync.php` compares `aed.external.last_run_at` against
`sync_interval_min` and exits 0 without contacting the upstream when the
interval has not elapsed. `--force` bypasses it for manual runs. The
setting now does something.

---

## 12. Smaller decisions

- **Timezone is configuration.** Timestamps are stored in UTC and
  rendered through `SYSTEM_CONFIG.app.timezone` (seeded to
  `Asia/Kuala_Lumpur`), so the board is readable locally without a
  hardcoded zone in PHP.
- **`X-Powered-By` is removed** on every response; it advertises the exact
  PHP build for free.
- **Rate-limit windows use an interpolated integer constant**, because
  MySQL will not accept a bound parameter inside `INTERVAL`.
- **`Request::clientIp()` reads `REMOTE_ADDR`** and relies on
  `mod_remoteip` having already substituted `CF-Connecting-IP`, so
  `AUDIT_TRAIL.ip_address` is the reporter and not `127.0.0.1`.
- **Registration returns a token immediately.** A user who has just
  registered is about to press SOS; forcing a second round-trip first is a
  good way to lose the report.

---

## 13. An arrival time was stored eight hours off

Found by a UI audit, and it is a data bug rather than a visual one.

**Symptom:** staff entering an arrival time of `14:00` saw `22:00` on the
page afterwards.

**Cause:** `<input type="datetime-local">` posts a wall-clock string with
no zone (`2026-11-30T14:00`). `Router::recordDispatch` passed it to
`strtotime()`, which resolves it in PHP's default zone — `UTC` here — so
14:00 was stored as 14:00 UTC. `Clock::display()` then converted that to
`Asia/Kuala_Lumpur` for the page: 22:00. An eight-hour error written
straight into a clinical record.

**Fix:** `Clock::toUtc()` parses the value in the configured display zone
(`app.timezone`) and normalises it to UTC before storage. The field also
now says which zone it expects.

**Verified:** entering `14:00` stores `2026-11-30 06:00:00` and renders
back as `30 Nov 2026, 14:00`.

## 14. Interface restructure

Prompted by the observation that the portal was structurally flat: every
page was `page-head` → stat row → one wide table → a form card.

| Area | Before | After |
|---|---|---|
| Alert board | One 9-column table; pending alerts were a coloured row you had to find | Pending alerts are a **queue of cards** ("Needs a dispatch"); history is a 6-column table |
| Board honesty | "refreshed <time>" implied live refresh that did not exist; 100-row cap was silent | "as of <time>" + explicit Refresh link; cap disclosed when reached |
| Board action | `onchange` auto-submit, no explicit control | Explicit **Apply** button; filter state in the URL |
| Alert detail | Dispatch form was a card beside the facts | Dispatch form is the first card, full width, three fields across |
| AED registry | List and 10-field create form on one page | List only, with **Add AED** → `/portal/aed/new` |
| AED status | MAINT applied instantly | Confirmation before a unit leaves the matching pool |
| Settings | 35 fields, one Save, no idea what changed | Seven per-group forms, each with its own Save; jump nav; run-scoped save |
| Navigation | Flat list of four nouns | **Respond** (board) and **Maintain** (registry, audit, settings) |

The settings split needed a server change too: `saveSettings()` now takes
a `group` and refuses keys outside it, so a hidden field from another
group cannot ride along. Verified by posting `map.default_zoom` together
with `app.version` under `group=MAP` — only the map value changed.

### Guideline fixes applied at the same time

`aria-current="page"` on the active nav link; `theme-color`; `:focus-visible`
on inputs instead of `:focus`; `touch-action: manipulation` and a tap
highlight; `text-wrap: balance` on headings; `color-scheme: light`;
minimum table widths so columns scroll instead of crushing;
`overflow-wrap` on table cells; `min-width: 0` on flex children;
`autocomplete="off"` / `spellcheck="false"` / `inputmode` on the fields
that need them; placeholders now show an example pattern; repeated "Open"
links carry a screen-reader-only alert reference; line clamps on long
audit and dispatch notes.

Two behaviours moved into `public/assets/portal.js` as progressive
enhancement — they guard failure modes, so the portal still works
without JavaScript: a double-submit guard, an unsaved-changes warning on
the settings and AED forms, and confirmation for status changes that
close an alert or take an AED out of service.

## 15. The audit trail is a log, so it is now laid out as one

The first version let every column size itself to its longest cell: equal
weight for columns holding a number and a sentence, a wide Detail column
with little in it, and the date repeated identically on every row.

The shipping fix keeps the column-per-fact layout — seven columns, which
is how this trail is scanned — and makes it legible:

| Change | Why |
|---|---|
| `<colgroup>` + `table-layout: fixed` | Id, When and IP get narrow fixed widths so Detail takes the remainder, instead of the widest cell setting every width |
| Rows grouped by day | The date was repeated identically in every row |
| Uniform rows, clamped detail | A 1000-character detail entry no longer stretches one row and misaligns the rest |
| Action pills tinted by category | Six visual families across thirteen codes; the label is still the signal |
| Summary chips | Entries / denied / failed logins — the numbers an examiner looks for |
| Natural page scroll | An earlier bounded scroll region sliced the last visible row in half and read as a rendering bug |
| Settings two-column grid | 35 full-width rows for values like `1.0.0` halved to half-width |

Settings are now **tabbed** as well: clicking a group in the bar above shows
only that group's form instead of stacking all seven on one page. The
selection is `?group=CODE` in the URL rather than a CSS toggle, so a
reload, a bookmark or the back button returns to the same form, it works
without JavaScript, and the save still redirects back to the tab you were
on.

A two-column "event sentence" layout was also built, then reverted at the
product owner's request: the seven-column table is the form the team
wants. Recording it because the experiment left a lesson — while editing
that version I left a duplicate `<td>` and a second `</tr>` in the row
template. The browser hoisted the orphan cell, so every row rendered a
stray value on its own line. PHP lint and the smoke test both passed;
only a screenshot caught it. Element counts against the rendered HTML
(`<td>` per row, `<tr>` per row plus day dividers) are the cheap check
that would have caught it sooner.

### Mobile

Two real defects, and one false alarm:

1. **Fixed.** The column track was `1fr` — that is `minmax(auto, 1fr)`, so
   the table's minimum width set the page's min-content size and stretched
   the whole document instead of scrolling inside `.table-wrap`. Now
   `minmax(0, 1fr)`.
2. **Fixed.** The sidebar user block could not shrink: a `nowrap` hospital
   name forced horizontal overflow. It truncates now, and the navigation
   groups collapse to one wrapped row with the decorative
   `aria-hidden` group labels hidden.
3. **False alarm.** Phone screenshots looked cropped and I initially
   treated it as overflow. Chrome refuses a window narrower than about
   485 CSS px, so `--window-size=420` produced a 420px image of a 485px
   viewport — the right-hand 65px were cut off by the screenshot, not by
   the CSS. `document.documentElement.clientWidth` exposed it. Verified
   properly at 500px.

Also worth recording: writing the throwaway preview harness with
PowerShell's `Set-Content -Encoding UTF8` put a BOM in front of
`declare(strict_types=1)`, which is a fatal error. The project files
themselves were unaffected — checked byte by byte — but a BOM scan is now
part of the cleanup ritual.

### How this was verified

Headless Chrome driven over the DevTools protocol: a real login session
cookie injected with `Network.setCookie`, the page navigated, and
`Page.captureScreenshot` taken of the full page. `--screenshot` alone only
renders an unauthenticated view, which is how the duplicate-cell bug
survived the previous round — the preview harness I had been using
rendered the same template but hid the defect behind representative data.

Two framing notes, both learned the hard way. `captureBeyondViewport`
stitches tall pages and produced a phantom duplicate of the summary at the
bottom of one capture — the HTML had only one. And Chrome will not open a
window narrower than about 485 CSS px, so `--window-size=420` yields a
420px crop of a 485px viewport; `document.documentElement.clientWidth` is
what exposes that.

## 16. AED stations were not editable, though the spec says they are

`AED-UCU-002 v2.0` §2.8 **UC_08 Manage_Location** is explicit:

> HAS_08_03: "To add **or edit** an AED station, the Admin enters
> location_name, building_floor, latitude, longitude, and
> operational_status"
>
> BR-08: "Only users with `user_role = 'ADMIN'` are permitted to create,
> update, or **remove** AED station records"

The portal only allowed a status change. Name, floor and coordinates were
write-once.

**Added**

| Piece | Purpose |
|---|---|
| `GET /portal/aed/{id}/edit` + `aed-edit.php` | Full edit form, ADMIN only |
| `POST /portal/aed/{id}` | Saves the fields, range-checks coordinates against C-08 (lat ±90, lng ±180), audits `LOCATION_UPDATED` |
| `AedRepository::update()` | The write itself; `source` is left alone so an admin correcting an imported row does not silently claim it |
| Audit detail | Records *which* fields moved ("changed floor, coordinates"), not just "updated" |

**Removal is a soft retire, not a DELETE.** `EMERGENCY_ALERT.nearest_aed_id`
is `ON DELETE SET NULL`, so a hard delete would strip the AED reference out
of every historical alert — precisely what UC_08 alternative flow A1
forbids ("without deleting historical alert references"). `AED_LOCATION`
gained `is_active TINYINT(1) NOT NULL DEFAULT 1`; retired units are
excluded from `sp_nearest_aed` and from keyword search, sort to the bottom
of the registry, carry a **Retired** badge, and can be restored.

**Verified** (curl against a running instance, then the database):

- edit page prefills `6.46310000` / `100.50640000`; saving latitude 6.4700
  and a new floor wrote both, audit read `Main Library: changed floor, coordinates`
- latitude `95` was rejected (302 back to the edit form), row unchanged
- retire → `is_active = 0`, audit `LOCATION_DELETED · Retired Main Library`,
  and `/api/aed/nearest` dropped AED 1 from the result set
- restore → `is_active = 1`
- STAFF: `GET .../edit` → **403**, `POST .../retire` → **403**
- smoke test 38/38, contrast 24/24

**Not built:** user management. The spec defines no use case for it and
grants no actor that power — see §15's list of UCs. That is a product
decision, not an omission.

## 17. UC_09 Manage_User (spec v3)

`AES-UCS-003 v3.0` adds **UC_09 Manage_User (HAS_04)** and renumbers the
tail of the list — View_Audit_Trail becomes **UC_10**, Send_Coordinates
**UC_11**. This is the first use case that gives an admin power over
accounts, including app (PUBLIC) users.

**Built**

| Piece | Purpose |
|---|---|
| `/portal/users` | Searchable directory across all three roles (HAS_09_02), with role and status badges |
| `/portal/users/new`, `/{id}/edit` | Create or edit; supertype and subtype rows written in one transaction (HAS_09_03/04) |
| Role change | Deletes the old subtype row and inserts the new one in the same transaction, so a PUBLIC_USER row can never linger on a STAFF account |
| `/status` | A1 suspend / reactivate, never delete (C-09) |
| `/password` | A2 admin-triggered reset; also revokes live tokens |

**Schema moved to the spec's vocabulary.** `SYSTEM_USER.is_active TINYINT`
became `account_status ENUM('ACTIVE','SUSPENDED')`, and
`AUDIT_TRAIL.action_type` gained `USER_MODIFIED` (named in UC_10's filter
example). `TokenService`, `Portal\Auth` and `AuthService` now test
`account_status`, so a suspended account loses both its portal session and
its API token.

**Guards**

- **E1** duplicate email/phone is rejected before insert, and the unique
  keys are caught as a second line of defence
- **E2** last-admin protection: an admin cannot demote or suspend
  themselves when `otherActiveAdmins() === 0`
- **E3** non-admin gets 403 on every Manage_User route
- Suspension calls `revokeAllFor()`, so the effect is immediate rather than
  waiting for a token to expire

**Verified** (curl, then the database)

- created a STAFF account (hospital + badge) and a PUBLIC account (blood type)
- duplicate email → rejected, account count unchanged
- suspend → `SUSPENDED`; the suspended user's login is refused with
  "This account is suspended."
- self-suspend as the only active admin → refused, status stays `ACTIVE`
- role change PUBLIC → STAFF on an existing account → `PUBLIC_USER` rows 0,
  `HOSPITAL_STAFF` rows 1
- password reset → sign-in with the new password succeeds
- STAFF gets 403 on `/portal/users` and `/portal/users/{id}/edit`
- audit trail shows `USER_MODIFIED` for create, suspend, reactivate,
  role change and password reset, each naming the account
- smoke 43/43 (was 40)

**Deviation carried forward:** v3's ERD gives `HOSPITAL_STAFF.hospital_unit`
and draws no `HOSPITAL` entity; this build keeps `hospital_id` because the
portal scopes a staff user's alert board by hospital. That is a BUILD_PLAN
§2 decision, not an accident.

## 18. The board had no map

The alert board listed coordinates but never drew them, even though
`SYSTEM_CONFIG` has carried `map.tile_url`, `map.attribution`,
`map.default_lat/lng` and `map.default_zoom` since the schema was written.

**Built**

| Piece | Detail |
|---|---|
| `public/assets/vendor/leaflet/` | Leaflet 1.9.4 **vendored**, not loaded from a CDN — the running app has no third-party runtime dependency and still works if the CDN is blocked |
| `public/assets/portal-map.js` | Reads the JSON payload embedded in each `.map` element; tile URL, attribution, centre and zoom all come from `SYSTEM_CONFIG` |
| `src/Portal/views/partials/map.php` + `View::mapBox()` | Payload embedded as an escaped `data-map` attribute — no inline script, and data cannot break out into markup |
| Board | Every active AED plus the **open** alerts (PENDING/ACTIVE); closed alerts would only add clutter |
| Alert detail | That alert's position plus the AED matched at report time |
| Labels | `AED <name> · <status>` and `SOS ALT-n · <incident>`, always visible; plain text through Leaflet's tooltip renderer, so an AED name can never become markup |
| `<noscript>` | Lists every point with coordinates, so the page still says something without JavaScript |

**Two bugs found while building it**

1. `marker.bringToFront()` followed by `getTooltip().setZIndexOffset()` threw
   inside Leaflet (`Cannot read properties of undefined (reading
   'parentNode')`) and left the map blank. Removed both; SOS labels already
   render above AED labels because the payload puts them last in DOM order.
2. The detail page crashed with `Undefined array key "nearest_aed_id"` —
   `v_alert_board` exposed the AED's *name* but not its id. Added
   `e.nearest_aed_id` to the view and guarded the read with `?? null`.

**Tile provider: OSM blocked us, and that is the real lesson.**

The first build used `tile.openstreetmap.org`, straight from the seed data.
It worked in testing and then returned **403 "Access blocked — App is not
following the tile usage policy"** on every tile, leaving a grid of
blocked-image placeholders. OSM's policy is explicit that applications
must not pull tiles this way, and their block page says so by name.

Tried, in order:

| Provider | Result |
|---|---|
| OpenStreetMap | 403 — usage-policy block |
| CARTO basemaps | Serves tiles, but watermarked "API key required" |
| OpenTopoMap | Works, but dropped several tiles (grey patches) and the topo style is cluttered at campus zoom |
| **Esri World Street Map** | **18/18 tiles, clean render, attribution renderable** — chosen |

Two consequences worth keeping:

1. `map.tile_url` did its job — switching providers was a settings change,
   not a code change. That is the argument for the config table, in
   miniature.
2. A tile failure no longer leaves broken images: `portal-map.js` attaches
   a `tileerror` handler that shows "Map tiles are unavailable — markers
   still show positions." The markers are the information that matters.

Note the URL scheme: Esri serves `{z}/{y}/{x}`, not `{z}/{x}/{y}`. The
order is commented in `db/seed.sql` because swapping it silently maps the
wrong place.

**Verified**

- board payload: 9 points (6 AED, 3 open SOS); 18 tiles loaded, 9 markers,
  9 labels, zero JavaScript errors
- detail payload: 2 points (SOS ALT-2 + its nearest AED), no PHP warning
- 403/404 tile responses now produce the fallback notice instead of broken
  placeholders
- screenshots reviewed at 1600×1100 for both pages

**Limitation worth stating in the report:** the demo relies on a public
tile service. Esri's endpoint is used here with attribution for coursework;
a real deployment would use its own ArcGIS account or a self-hosted tile
cache, and would proxy tiles server-side so the origin is not hit by every
staff browser.

## 19. The alert detail is a workspace, not a stack of cards

This supersedes the full-width detail layout described in §14. Adding the
map (§18) made the width problem impossible to ignore: at 1,500px every
card was full width, the three dispatch fields were ~380px each, the notes
box was ~1,160px, and the two fact cards sat side by side with their tops
out of line.

**The 20px that would not line up.** `.card + .card { margin-top: 20px }`
also matched the two cards inside `.grid.grid--2`, because they are
adjacent siblings. Grid then stretched both to the same row height: the
right card started 20px lower *and* ended at the same bottom. Measured
card tops in the reported screenshot: 222px and 246px at 125% scaling —
exactly the spacing rule meant for cards stacked in page flow.

**What changed**

| Before | After |
|---|---|
| One full-width column | `.alert-layout`: main column = location map + dispatch form + history; side column = incident facts + reporter/destination. Independent columns, so a short card keeps its natural height instead of being padded out to match a long one |
| Card margin inherited inside the grid | Scoped override (`.alert-layout .card + .card`, `.grid > .card + .card`) |
| Status badge floated at the bottom-right | Beside `ALT-3` in the page header |
| Status shown twice; "Closed at —" always rendered | Status once; a **Closed** row only when a close time exists; nearest AED moved from reporter to incident |
| Dispatch log: `short` for When, `display` for Arrived; no column widths | Fixed widths (112 / 92 / 112 / 124 / 112 + auto), `short` for both, full timestamp in the cell's `title` |
| Notes clamp applied to the `<td>` | Clamp moved to an inner `<div>`: a `display:-webkit-box` td stopped contributing its height to the row, so a third line bled under the next row |
| Dispatch statuses fell back to the raw enum ("ARRIVED") | `View::statusBadge()` maps DISPATCHED / EN_ROUTE / ARRIVED to the labelled badges |

Below 1440px the page is one column in reading order **map → form → facts
→ log**, and the six-column log keeps its 700px minimum and scrolls inside
its own card rather than crushing.

**Verified**

- rendered at 1512×900, 1280 and 500px against mocked data, with Leaflet
  loaded and Esri tiles drawn (2 points, no PHP warning)
- notes clamp to two lines; the next row no longer sits under the overflow
- one status badge in the header; no "Closed at —" on an open alert
- contrast check 24/24; `php -l` clean on the view, `View.php` and the
  router

The full smoke test was not run against a database in this session: no
MySQL or web server was running, and `tools/smoke-test.php` needs both.

## Known limitations

- **Android client not started.** The API contract it needs is finished
  and covered by the smoke test.
- **HYBRID conflict resolution is partial.** Upstream rows carry
  `source = 'EXTERNAL_API'` and an `external_ref`, so a sync can only ever
  upsert other upstream rows and never overwrites a hand-entered one.
  That satisfies "manual wins" in practice, but it is provenance-based
  rather than a true field-level merge: an upstream row and a manual row
  describing the *same physical AED* will coexist as two rows. Resolving
  that needs a matching rule (probably proximity + name) and is a
  deliberate non-goal for now.
- **No password reset.** Staff accounts are provisioned by an
  administrator; a self-service reset needs an email channel that is out
  of scope.
- **Sessions live in PHP's default file store.** Fine for one host;
  a second app server would need a shared session store.
- **The nearest-AED search is a bounding box, then Haversine**, with a
  widened fallback box. Correct for a campus; it would want a spatial
  index at city scale.
