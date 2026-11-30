# AEDFinder & Hospital Alert System — Build Plan v1

**Project:** UUM Operating System group project (Emergency Response and Public Safety)
**Server:** legacy PC, Debian 12 (bookworm), dorm, 24/7
**Stack:** Apache 2.4 (mpm_event) + php8.2-fpm + MariaDB 10.11 + Cloudflare Tunnel
**Client:** Android, native Java
**Author:** build plan prepared for group review — **no code written yet**

---

## 0. Decisions locked by this plan

| Decision | Choice | Why |
|---|---|---|
| Web server | Apache 2.4, `mpm_event` + `php8.2-fpm` | Legible config for the report; **not** `mod_php`/prefork, which forks a full PHP process per request and will thrash a legacy PC |
| DB | MariaDB 10.11 LTS | Debian 12 default; LTS support cycle is easy to justify |
| Listen address | `127.0.0.1:8080` only | Zero inbound attack surface; TLS terminated at Cloudflare edge |
| Origin TLS | Cloudflare Origin CA cert, SSL mode **Full (strict)** | Certbot HTTP-01 is *impossible* behind this tunnel; no renewal to fail on demo day |
| Domain | keep registrar, **nameservers → Cloudflare** | Required for tunnel public hostnames |
| Access | admin hostname only; public portal = app login | Lecturer path must have zero friction |
| App role | thin client — no Haversine, no alert logic | Enables iOS later with no server change |
| Auth | per-user token issued at registration | Extracting a static key from an APK is trivial |
| Portal language | **PHP 8.2** (PDO, prepared statements) | Matches the stack the use-case spec already commits to (C-07, C-10) and the report's "web server" narrative |
| Figma artefacts | visual + interaction reference only | The Make file is React/TS; deploying it would remove PHP, PDO and php-fpm from the story |
| AED data source | `MANUAL` (hospital enters) **or** `EXTERNAL_API` sync, switchable at runtime | `aed.source_mode = MANUAL \| API \| HYBRID` |
| API settings | all in `SYSTEM_CONFIG` table, secrets encrypted at rest | See `docs/SYSTEM_CONFIG.md`; nothing hardcoded in PHP or the app |
| Persona | campus AED network + UUM Health Centre as receiving ED; `HOSPITAL` table allows more | Matches the AED locations already in the prototype |

---

## 1. Architecture

```
  [Android app]  ──HTTPS(443)──►  Cloudflare edge
                                     │  TLS terminates here
                                     │  (Access policy only on admin.*)
                                     ▼
                            cloudflared  (systemd, outbound-only)
                                     │  http://127.0.0.1:8080
                                     ▼
                     ┌──────────────────────────────┐
                     │ Apache 2.4  mpm_event        │
                     │  mod_remoteip  mod_headers   │
                     │  proxy_fcgi → php8.2-fpm     │
                     └──────────────┬───────────────┘
                                    │ PDO, 127.0.0.1:3306
                                    ▼
                          ┌────────────────────┐
                          │ MariaDB 10.11      │
                          │  app user (no DDL) │
                          └────────────────────┘
```

**Three trust boundaries, all demonstrable:**

1. **Edge** — public TLS, WAF, optional zero-trust identity. Nothing on the server is directly reachable.
2. **Loopback HTTP** — `cloudflared` → Apache over `127.0.0.1`. Traffic never leaves the host.
3. **Loopback DB** — Apache/PHP → MariaDB over `127.0.0.1`. `ss -tulpn` proves 3306 is not externally bound.

`ufw default deny incoming` with a single rule for SSH from the dorm LAN. No 80, no 443, no router port forwarding.

---

## 2. Model changes adopted

Resolutions to the defects found in review of `AED-UCU-002 v2.0` and the EERD.

| # | Defect | Resolution |
|---|---|---|
| 1 | No destination hospital | add `HOSPITAL`; FK `hospital_id` on `HOSPITAL_STAFF` and `EMERGENCY_ALERT`; drop `hospital_unit` (keep as ward/unit text if desired) |
| 2 | Register/Login missing but assumed by pre-conditions | add **UC_11 `Authenticate_User`** (shared by both subsystems) |
| 3 | `Display_Information` / `Obtain_Coordinate` actor modelling wrong | `Display_Information` ← `Users`; `Obtain_Coordinate` ← `Users` + device Location Provider (system actor). Remove Hospital Alert System as primary actor from both |
| 4 | Nearest-AED computed twice, contradictory rules | **server owns proximity**, client only displays. Delete Haversine from UC_03; UC_03 becomes an include of the server-side step, or is folded into UC_02 |
| 5 | `<<include>>` puts a spatial query in front of the SOS POST | remove `<<include>>`; POST alert immediately with coordinates only; server resolves nearest AED and returns it in the response. Delete BR-03 and exceptional flow E1 |
| 6 | Coordinate pair reads as padding | `Authenticate_User` added; `Obtain_Coordinate` (device) and `Send_Coordinates` (server API) now have genuinely different owners |
| 7 | Audit cannot log failed auth | `AUDIT_TRAIL.actor_user_id` nullable + `actor_label VARCHAR(60)` |
| 8 | `ip_address` always `127.0.0.1` | `mod_remoteip` + `RemoteIPHeader CF-Connecting-IP` |
| 9 | Anonymous bystander impossible | `reporter_user_id` nullable + `reporter_phone VARCHAR(20)` |
| 10 | Free-text where literals are specified | `incident_type`, `action_type` → ENUM |
| 11 | False GPS precision | keep `DECIMAL(10,8)/(11,8)` but add `accuracy_m SMALLINT` and `device_time DATETIME` |
| 12 | No closure timestamp | `DISPATCH_LOG.close_time DATETIME`, `closed_by_staff_id` |
| 13 | Audit relationship drawn from SYSTEM_ADMIN | redraw from `SYSTEM_USER` |

---

## 3. Schema

Target: 9 tables. Only the decisive DDL is shown here; full file ships with the scaffold.

```sql
CREATE DATABASE aedfinder CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci;

CREATE TABLE HOSPITAL (
  hospital_id   INT AUTO_INCREMENT PRIMARY KEY,
  hospital_name VARCHAR(120) NOT NULL,
  district      VARCHAR(60)  NOT NULL,
  contact_no    VARCHAR(20)  NOT NULL
);

CREATE TABLE SYSTEM_USER (
  user_id       INT AUTO_INCREMENT PRIMARY KEY,
  full_name     VARCHAR(100) NOT NULL,
  email         VARCHAR(100) NULL,
  phone_number  VARCHAR(20)  NOT NULL,
  password_hash VARCHAR(255) NULL,          -- NULL = guest reporter
  user_role     ENUM('PUBLIC','STAFF','ADMIN') NOT NULL,
  created_at    TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
  UNIQUE KEY uq_email (email),
  UNIQUE KEY uq_phone (phone_number)
);
-- PUBLIC_USER / HOSPITAL_STAFF / SYSTEM_ADMIN: PK/FK user_id, ON DELETE CASCADE

CREATE TABLE AED_LOCATION (
  aed_id              INT AUTO_INCREMENT PRIMARY KEY,
  managed_by_admin_id INT NOT NULL,
  location_name       VARCHAR(120) NOT NULL,
  building_floor      VARCHAR(60)  NULL,
  latitude            DECIMAL(10,8) NOT NULL,
  longitude           DECIMAL(11,8) NOT NULL,
  operational_status  ENUM('AVAILABLE','IN_USE','MAINT') NOT NULL DEFAULT 'AVAILABLE',
  updated_at          TIMESTAMP DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  CONSTRAINT fk_aed_admin FOREIGN KEY (managed_by_admin_id)
    REFERENCES SYSTEM_ADMIN(user_id) ON DELETE RESTRICT,
  CONSTRAINT ck_aed_lat CHECK (latitude  BETWEEN -90  AND 90),
  CONSTRAINT ck_aed_lng CHECK (longitude BETWEEN -180 AND 180),
  KEY idx_aed_status (operational_status),
  KEY idx_aed_geo (latitude, longitude)
);

CREATE TABLE EMERGENCY_ALERT (
  alert_id         INT AUTO_INCREMENT PRIMARY KEY,
  hospital_id      INT NOT NULL,
  reporter_user_id INT NULL,                -- NULL = guest bystander
  reporter_phone   VARCHAR(20) NULL,
  nearest_aed_id   INT NULL,                -- snapshot at report time
  latitude         DECIMAL(10,8) NOT NULL,
  longitude        DECIMAL(11,8) NOT NULL,
  accuracy_m       SMALLINT NULL,
  incident_type    ENUM('CARDIAC_ARREST','UNRESPONSIVE','URGENT_CARDIAC_SOS','OTHER')
                     NOT NULL DEFAULT 'URGENT_CARDIAC_SOS',
  checkin_time     TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
  device_time      DATETIME NULL,
  alert_status     ENUM('PENDING','ACTIVE','CLOSED') NOT NULL DEFAULT 'PENDING',
  remarks          TEXT NULL,
  updated_at       TIMESTAMP DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  CONSTRAINT fk_alert_hospital FOREIGN KEY (hospital_id) REFERENCES HOSPITAL(hospital_id),
  CONSTRAINT fk_alert_reporter FOREIGN KEY (reporter_user_id) REFERENCES PUBLIC_USER(user_id),
  CONSTRAINT fk_alert_aed FOREIGN KEY (nearest_aed_id) REFERENCES AED_LOCATION(aed_id),
  CONSTRAINT ck_alert_lat CHECK (latitude  BETWEEN -90  AND 90),
  CONSTRAINT ck_alert_lng CHECK (longitude BETWEEN -180 AND 180),
  KEY idx_alert_board (alert_status, checkin_time),
  KEY idx_alert_hospital (hospital_id, alert_status)
);

CREATE TABLE AUDIT_TRAIL (
  audit_id        BIGINT AUTO_INCREMENT PRIMARY KEY,
  actor_user_id   INT NULL,                 -- NULL for failed/unknown attempts
  actor_label     VARCHAR(60) NULL,         -- 'anonymous', attempted email, token id
  action_type     ENUM('AUTH_SUCCESS','AUTH_FAILED','ALERT_RECEIVED','ALERT_VIEWED',
                       'DISPATCH_UPDATED','LOCATION_UPDATED','AUDIT_VIEWED',
                       'ACCESS_DENIED') NOT NULL,
  target_table    VARCHAR(50) NULL,
  target_record_id INT NULL,
  action_details  TEXT NULL,
  ip_address      VARCHAR(45) NULL,         -- requires mod_remoteip
  logged_at       TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
  KEY idx_audit_time (logged_at),
  KEY idx_audit_actor (actor_user_id)
);
```

### Least-privilege grants (this is report material, screenshot it)

```sql
CREATE USER 'aed_app'@'127.0.0.1' IDENTIFIED BY '<strong>';
GRANT SELECT, INSERT, UPDATE, DELETE ON aedfinder.* TO 'aed_app'@'127.0.0.1';
-- audit trail is append-only at the privilege layer, not just by convention
GRANT SELECT, INSERT ON aedfinder.AUDIT_TRAIL TO 'aed_app'@'127.0.0.1';
REVOKE UPDATE, DELETE ON aedfinder.AUDIT_TRAIL FROM 'aed_app'@'127.0.0.1';
FLUSH PRIVILEGES;
```

Then prove it: `UPDATE AUDIT_TRAIL SET ...` as `aed_app` must fail with a privilege error. That single screenshot answers BR-09 with evidence rather than a promise.

### Nearest-AED query (server-side, bounding box then Haversine)

```sql
SELECT aed_id, location_name, building_floor,
       6371 * 2 * ASIN(SQRT(
         POWER(SIN(RADIANS(:lat - latitude) / 2), 2) +
         COS(RADIANS(:lat)) * COS(RADIANS(latitude)) *
         POWER(SIN(RADIANS(:lng - longitude) / 2), 2)
       )) AS distance_km
FROM AED_LOCATION
WHERE operational_status = 'AVAILABLE'
  AND latitude  BETWEEN :lat_min AND :lat_max
  AND longitude BETWEEN :lng_min AND :lng_max
ORDER BY distance_km
LIMIT 3;
```

Note: `BETWEEN` needs **distinct** bound parameters, not a reused `:lat`. PDO with native prepares (`ATTR_EMULATE_PREPARES => false`) rejects a named placeholder used twice. Set `:lat_min/:lat_max` from PHP (`±0.05°` ≈ 5.5 km) and keep emulation **off**.

---

## 4. Use case → endpoint map

| UC | Endpoint | Side |
|---|---|---|
| UC_11 Authenticate_User | `POST /api/auth/register`, `POST /api/auth/login` | both |
| UC_01 Search_AED | `GET /api/aed/search?lat=&lng=&q=` | app → API |
| UC_02 Trigger_Alert | `POST /api/alerts` | app → API |
| UC_03 Get_nearby_AED_Location | resolved inside `POST /api/alerts` and `GET /api/aed/nearest` | server |
| UC_04 Display_Information | response payload; rendered client-side | app |
| UC_05 Obtain_Coordinate | device `LocationManager`; no endpoint | app |
| UC_10 Send_Coordinates | the server side of `POST /api/alerts` | server |
| UC_06 View_Alert | `GET /portal/alerts` | web |
| UC_07 Manage_Dispatch_Log | `POST /portal/alerts/{id}/dispatch` | web |
| UC_08 Manage_Location | `GET/POST /portal/aed` | web |
| UC_09 View_Audit_Trail | `GET /portal/audit` | web |

`POST /api/alerts` is the single critical path. It must never block on the AED lookup: resolve nearest AED after the INSERT, before the response, with a statement timeout.

---

## 5. Server build sequence (Debian 12)

Ordered so each step has a screenshot checkpoint. Columns: step → command → what to capture.

1. **Base** — hostname `aedfinder`, static DHCP reservation, SSH key-only (`PasswordAuthentication no`, `PermitRootLogin no`), `timedatectl` shows NTP synced.
2. **Patch** — `apt update && apt full-upgrade -y`; install and enable `unattended-upgrades`.
3. **Packages** — `apt install apache2 mariadb-server php8.2-fpm php8.2-mysql php8.2-mbstring php8.2-curl libapache2-mod-security2`.
4. **MPM** — `a2dismod mpm_prefork && a2enmod mpm_event proxy_fcgi setenvif remoteip headers ssl`.
5. **PHP-FPM** — `a2enconf php8.2-fpm`, verify `php -v` and `systemctl status php8.2-fpm`.
6. **Bind loopback** — edit `/etc/apache2/ports.conf`: replace `Listen 80` with `Listen 127.0.0.1:8080`. Add `RemoteIPHeader CF-Connecting-IP` and `RemoteIPInternalProxy 127.0.0.1`.
7. **Vhost** — `aedfinder.conf` at `*:8080`, `DocumentRoot /var/www/aedfinder/public`, `AllowOverride All`, `Header always set X-Content-Type-Options nosniff`, `Header always set Referrer-Policy same-origin`.
8. **DB** — `mariadb_secure_installation`, create schema, create `aed_app` with the grants above, `bind-address = 127.0.0.1` in `50-server.cnf`.
9. **Firewall** — `ufw default deny incoming`, `ufw allow from <dorm LAN CIDR> to any port 22 proto tcp`, `ufw enable`.
10. **Tunnel** — `cloudflared` service, `config.yml` ingress mapping hostnames → `http://127.0.0.1:8080`, then `cloudflared tunnel route dns`. Migrate off any quick tunnel.
11. **TLS at origin** *(optional, +marks)* — Cloudflare Origin CA cert → Apache `SSLCertificateFile/KeyFile`, VSite `*:8443` internal, SSL mode **Full (strict)**.
12. **Backups** — `systemd` timer running `mariadb-dump --single-transaction` nightly, then `rclone copy` **off the machine**. Weekly `logrotate`. Restore once, on purpose, and record it.
13. **Hardening** — `fail2ban` for SSH, `MaxRequestWorkers` tuned to RAM, MariaDB `innodb_buffer_pool_size` ≈ 25–40% of RAM.

### Evidence to capture (do this from day one, not in week 14)

- `ss -tulpn` — proves nothing listens externally except SSH
- `ufw status verbose`
- `systemctl status apache2 php8.2-fpm mariadb cloudflared`
- `journalctl -u cloudflared --since today`
- `SHOW GRANTS FOR 'aed_app'@'127.0.0.1'` and the failed `UPDATE AUDIT_TRAIL`
- `curl -I https://<host>` from outside — TLS chain, HSTS, server header
- `df -h`, `free -m`, `top` under a synthetic load

---

## 6. Android plan (Java)

- `minSdk 24`, `targetSdk 34`, XML layouts (no Compose), OkHttp or `HttpURLConnection`.
- **Location: `LocationManager`, not FusedLocationProviderClient.** No Play Services dependency, works on any device, and it's the OS service the course is actually about. Read `getLastKnownLocation()` for GPS *and* NETWORK providers first, then request a single fresh fix with a timeout.
- Manifest: `ACCESS_FINE_LOCATION` **and** `ACCESS_COARSE_LOCATION` (both, or Android 12+ requests nothing). Runtime prompt at first use. No background location needed.
- Threading: `ExecutorService` + `Handler(Looper.getMainLooper())`. Not `AsyncTask` (removed).
- Token in `SharedPreferences`. Note in the report that a real deployment would use `EncryptedSharedPreferences` or the Keystore.
- **Build the manual-location fallback first.** Indoor GPS lock will fail in a tutorial room; alternative flow A1 already specifies manual zone selection. Having it built means the demo cannot die on a location fix.
- Screens: Home/SOS → confirm → result (AED + alert ref) → nearby AED list. Keep it to four.

---

## 7. Report structure against the 70 marks

| Section | Marks | Content | Evidence needed |
|---|---|---|---|
| Introduction | 10 | Devices used, ≤1 page | **actual photos** of phone, server, admin PC |
| Diagram (components) | 10 | §1 architecture, redrawn | the three trust boundaries labelled |
| Setup — mobile | 12 | Android Studio install, SDK, permissions, APK signing | screenshots |
| Setup — Linux server | 12 | §5 steps 1–8, 12–13 | command output, not prose |
| Setup — user device | 8 | browser access, HTTPS, roles | browser + cert screenshots |
| Setup — network | 8 | tunnel, loopback-only, ufw, DNS | `ss`, `ufw`, `dig`, `curl -I` |
| Conclusion | 10 | vs PulsePoint / GoodSAM / WhatsApp groups | honest gap analysis |

Conclusion argument that actually holds up: PulsePoint is US/Canada/Australia only; there is no national Malaysian AED registry API, so local coverage is the gap; and the hospital notification loop closes what consumer AED apps leave open. Add the standard "does not replace 999" disclaimer.

---

## 8. Demo script

| t | Component | Action |
|---|---|---|
| 0:00 | — | QR code on slide → lecturer scans, portal opens on their phone |
| 0:30 | Mobile | Bystander SOS: 2 taps, location captured, AED + alert ref shown |
| 1:15 | Linux | Terminal: `systemctl status`, `journalctl -u cloudflared`, then the new alert row via `mariadb -e` |
| 2:15 | User device | Lecturer's phone refreshes; the alert is on their screen |
| 2:45 | Network | `ufw status`, `ss -tulpn` (3306 on loopback only), `curl -I` for TLS |
| 3:15 | Web | Staff view → assign unit → status updates → audit trail shows the whole chain |
| 4:00 | Close | Failed-login shown in the audit trail; failed `UPDATE AUDIT_TRAIL` proves append-only |

---

## 9. Open items

1. **Domain nameservers must move to Cloudflare** — blocking for public hostnames.
2. Access policy: admin hostname only (assumed). If Access is ever put on the API hostname, the Android app needs Service Auth headers or a Bypass policy.
3. Confirm server RAM/disk (affects `MaxRequestWorkers`, `innodb_buffer_pool_size`, and whether a UPS is worth suggesting).
4. Group size and demo date — determines how much of §7/§8 can be parallelised.
5. iOS: deferred, but the thin-client decision means no server change is needed later.
6. `SYSTEM_CONFIG` key catalogue is now authoritative in `docs/SYSTEM_CONFIG.md`; the DDL there replaces the sketch in §3.
7. Upstream AED API: is there a real endpoint, or does the hospital enter rows and the sync stays disabled? The schema supports both without change.

---

## Appendix A — Design tokens (from the Figma reference)

Extracted from the Make prototype so the PHP portal and the Android app match the designs you already have. These are the semantic roles, not a full palette.

| Token | Value | Used for |
|---|---|---|
| `--brand-navy` | `#17365D` | Sidebar, page headings, toast background |
| `--action-blue` | `#2563EB` | Primary buttons, links, active nav |
| `--action-tint` | `#EFF6FF` | Selected nav, info panels |
| `--emergency-red` | `#DC2626` | SOS button, pending alerts, destructive |
| `--emergency-tint` | `#FEF2F2` | Pending-alert banner background |
| `--success` | `#047857` | Available / closed / resolved |
| `--success-tint` | `#ECFDF5` | Success badges |
| `--warning` | `#F59E0B` | In use, maintenance, active |
| `--text-strong` | `#1E293B` | Headings, table cells |
| `--text-muted` | `#475569` | Captions, secondary values |
| `--border` | `#E2E8F0` | Card and input borders |
| `--surface` | `#FFFFFF` | Cards, sidebar content |
| `--canvas` | `#F8FAFC` | Page background |
| `--radius-card` | `12px` | Portal cards, inputs |
| `--radius-mobile` | `24px` | Mobile cards and sheets |
| `--touch-min` | `44px` | Minimum hit area, both clients |

Two notes. The prototype's red-on-red-tint banner (`#DC2626` on `#FEF2F2`) is around 4.5:1 — verify it with a contrast checker before the report, because pending alerts are the one place low contrast costs you credibility. And status must never be conveyed by colour alone: the prototype already pairs every dot with a text label, so keep that.
