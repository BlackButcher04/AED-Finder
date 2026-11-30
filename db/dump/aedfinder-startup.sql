-- =====================================================================
-- AEDFinder & Hospital Alert System - startup database dump
--
-- Version       : 1.0.0
-- Generated     : 2026-11-30
-- Target        : MariaDB 10.11 (built and verified on MariaDB 11.4.13)
-- Character set : utf8mb4 / utf8mb4_unicode_ci
-- Method        : assembled from db/schema.sql + db/seed.sql, not mariadb-dump
--
-- WHAT THIS FILE IS
--   The database half of docs/DEV_SETUP.md section 3 in a single import:
--   11 tables, the v_alert_board view, sp_nearest_aed, the two
--   AUDIT_TRAIL triggers, and the demonstration rows.
--
-- IMPORT (into a FRESH database)
--   mariadb -u root -p --default-character-set=utf8mb4 < db/dump/aedfinder-startup.sql
--   or, from inside the client:  source db/dump/aedfinder-startup.sql
--
--   --default-character-set=utf8mb4 is not optional: without it the
--   client re-encodes the file and seeded text arrives double-encoded.
--   See docs/DEV_SETUP.md section 8.
--
-- TO START OVER
--   DROP DATABASE aedfinder;   -- then import this file again
--   Nothing here drops or deletes anything. If the tables already
--   exist, the import stops at the first CREATE TABLE, by design.
--
-- DELIBERATELY NOT INCLUDED
--   * GRANTs, roles and the aed_app account - that is db/grants.sql,
--     because the password is per-host and must not travel in a dump.
--   * password_hash - NULL on purpose so no known credential ships in a
--     dump. After importing, set development passwords with
--       php tools/dev_seed_passwords.php
--   * config/config.key - the SYSTEM_CONFIG ciphertext below cannot be
--     read without it, and the key is never stored in the database.
--
-- EXPECTED AFTER IMPORT
--   HOSPITAL 2 | SYSTEM_USER 3 | PUBLIC_USER 1 | HOSPITAL_STAFF 1
--   SYSTEM_ADMIN 1 | AED_LOCATION 6 | EMERGENCY_ALERT 6
--   DISPATCH_LOG 4 | AUDIT_TRAIL 6 | API_TOKEN 0 | SYSTEM_CONFIG 35
--   plus 1 view (v_alert_board), 1 procedure (sp_nearest_aed) and
--   2 triggers (trg_audit_trail_no_update, trg_audit_trail_no_delete).
-- =====================================================================

SET NAMES utf8mb4;

-- #####################################################################
-- SECTION 1 OF 2 - SCHEMA  (db/schema.sql, unmodified)
-- #####################################################################
-- =====================================================================
-- AEDFinder & Hospital Alert System — MariaDB 10.11 schema
-- Debian 12 · Apache 2.4 + php8.2-fpm · MariaDB 10.11
-- Run as root:  mariadb < db/schema.sql
-- =====================================================================

CREATE DATABASE IF NOT EXISTS aedfinder
  CHARACTER SET utf8mb4
  COLLATE utf8mb4_unicode_ci;

USE aedfinder;

-- ---------------------------------------------------------------------
-- 1. HOSPITAL — the receiving ED. Gives alerts a destination and lets
--    the portal scope dashboards, audit queries and the AED registry.
-- ---------------------------------------------------------------------
CREATE TABLE HOSPITAL (
  hospital_id      INT AUTO_INCREMENT PRIMARY KEY,
  hospital_name    VARCHAR(120) NOT NULL,
  district         VARCHAR(60)  NOT NULL,
  contact_no       VARCHAR(20)  NOT NULL,
  is_active        TINYINT(1)   NOT NULL DEFAULT 1,
  created_at       TIMESTAMP    DEFAULT CURRENT_TIMESTAMP
) ENGINE=InnoDB;

-- ---------------------------------------------------------------------
-- 2. SYSTEM_USER supertype + disjoint total specialisation
-- ---------------------------------------------------------------------
CREATE TABLE SYSTEM_USER (
  user_id        INT AUTO_INCREMENT PRIMARY KEY,
  full_name      VARCHAR(100) NOT NULL,
  email          VARCHAR(100) NULL,
  phone_number   VARCHAR(20)  NOT NULL,
  password_hash  VARCHAR(255) NULL,          -- NULL = guest reporter, no login
  user_role      ENUM('PUBLIC','STAFF','ADMIN') NOT NULL,
  -- UC_09 C-09: accounts with history are suspended, never deleted, so the
  -- FK from EMERGENCY_ALERT / DISPATCH_LOG never has to cascade or null out.
  account_status ENUM('ACTIVE','SUSPENDED') NOT NULL DEFAULT 'ACTIVE',
  created_at     TIMESTAMP    DEFAULT CURRENT_TIMESTAMP,
  UNIQUE KEY uq_user_email (email),
  UNIQUE KEY uq_user_phone (phone_number),
  KEY idx_user_role (user_role)
) ENGINE=InnoDB;

CREATE TABLE PUBLIC_USER (
  user_id          INT PRIMARY KEY,
  emergency_contact VARCHAR(20) NULL,
  blood_type       VARCHAR(5)  NULL,
  medical_notes    TEXT        NULL,
  device_token     VARCHAR(255) NULL,
  CONSTRAINT fk_public_user FOREIGN KEY (user_id)
    REFERENCES SYSTEM_USER(user_id) ON DELETE CASCADE
) ENGINE=InnoDB;

CREATE TABLE HOSPITAL_STAFF (
  user_id        INT PRIMARY KEY,
  hospital_id    INT NOT NULL,
  staff_badge_no VARCHAR(30) NOT NULL,
  department     VARCHAR(60) NULL,
  shift_status   ENUM('ON','OFF') NOT NULL DEFAULT 'ON',
  CONSTRAINT fk_staff_user FOREIGN KEY (user_id)
    REFERENCES SYSTEM_USER(user_id) ON DELETE CASCADE,
  CONSTRAINT fk_staff_hospital FOREIGN KEY (hospital_id)
    REFERENCES HOSPITAL(hospital_id) ON DELETE RESTRICT,
  UNIQUE KEY uq_staff_badge (staff_badge_no)
) ENGINE=InnoDB;

CREATE TABLE SYSTEM_ADMIN (
  user_id       INT PRIMARY KEY,
  admin_level   VARCHAR(30) NOT NULL DEFAULT 'STANDARD',
  access_scope  VARCHAR(60) NULL,
  last_login_ip VARCHAR(45) NULL,
  CONSTRAINT fk_admin_user FOREIGN KEY (user_id)
    REFERENCES SYSTEM_USER(user_id) ON DELETE CASCADE
) ENGINE=InnoDB;

-- ---------------------------------------------------------------------
-- 2b. API_TOKEN — bearer tokens for the Android client.
--     Only the SHA-256 of the token is stored: a database dump cannot be
--     replayed against the API. Issued on register/login, revocable.
-- ---------------------------------------------------------------------
CREATE TABLE API_TOKEN (
  token_id     BIGINT AUTO_INCREMENT PRIMARY KEY,
  user_id      INT NOT NULL,
  token_hash   CHAR(64) NOT NULL,
  device_label VARCHAR(80) NULL,
  issued_at    TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
  expires_at   TIMESTAMP NULL,
  revoked_at   TIMESTAMP NULL,
  last_used_at TIMESTAMP NULL,
  CONSTRAINT fk_token_user FOREIGN KEY (user_id)
    REFERENCES SYSTEM_USER(user_id) ON DELETE CASCADE,
  UNIQUE KEY uq_token_hash (token_hash),
  KEY idx_token_user (user_id, revoked_at)
) ENGINE=InnoDB;

-- ---------------------------------------------------------------------
-- 3. AED_LOCATION — hospital-entered rows and API-synced rows coexist.
--    `source` records provenance; `external_ref` is the upsert key.
-- ---------------------------------------------------------------------
CREATE TABLE AED_LOCATION (
  aed_id              INT AUTO_INCREMENT PRIMARY KEY,
  hospital_id         INT NULL,              -- NULL = unassigned / shared
  managed_by_admin_id INT NULL,              -- NULL = imported, not hand-entered
  source              ENUM('MANUAL','IMPORT','EXTERNAL_API') NOT NULL DEFAULT 'MANUAL',
  external_ref        VARCHAR(80) NULL,      -- upstream identifier for upsert
  location_name       VARCHAR(120) NOT NULL,
  building_name       VARCHAR(120) NULL,
  building_floor      VARCHAR(60)  NULL,
  latitude            DECIMAL(10,8) NOT NULL,
  longitude           DECIMAL(11,8) NOT NULL,
  operational_status  ENUM('AVAILABLE','IN_USE','MAINT') NOT NULL DEFAULT 'AVAILABLE',
  -- Retiring a unit is a soft delete. A hard DELETE would let
  -- EMERGENCY_ALERT.nearest_aed_id fall to NULL (the FK is ON DELETE SET
  -- NULL), erasing which AED a historical alert was matched to — which
  -- UC_08 A1 explicitly forbids.
  is_active           TINYINT(1)   NOT NULL DEFAULT 1,
  last_synced_at      TIMESTAMP NULL,
  updated_at          TIMESTAMP DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  CONSTRAINT fk_aed_hospital FOREIGN KEY (hospital_id)
    REFERENCES HOSPITAL(hospital_id) ON DELETE SET NULL,
  CONSTRAINT fk_aed_admin FOREIGN KEY (managed_by_admin_id)
    REFERENCES SYSTEM_ADMIN(user_id) ON DELETE SET NULL,
  CONSTRAINT ck_aed_lat CHECK (latitude  BETWEEN -90  AND 90),
  CONSTRAINT ck_aed_lng CHECK (longitude BETWEEN -180 AND 180),
  UNIQUE KEY uq_aed_external (source, external_ref),
  KEY idx_aed_status (operational_status),
  KEY idx_aed_geo (latitude, longitude)
) ENGINE=InnoDB;

-- ---------------------------------------------------------------------
-- 4. EMERGENCY_ALERT — the GPS check-in.
--    reporter_user_id is NULL for a guest bystander (reporter_phone only).
--    nearest_aed_id is a point-in-time snapshot, not a live join.
-- ---------------------------------------------------------------------
CREATE TABLE EMERGENCY_ALERT (
  alert_id         INT AUTO_INCREMENT PRIMARY KEY,
  hospital_id      INT NULL,
  reporter_user_id INT NULL,
  reporter_phone   VARCHAR(20) NULL,
  nearest_aed_id   INT NULL,
  latitude         DECIMAL(10,8) NOT NULL,
  longitude        DECIMAL(11,8) NOT NULL,
  accuracy_m       SMALLINT NULL,
  device_time      DATETIME NULL,
  incident_type    ENUM('CARDIAC_ARREST','UNRESPONSIVE','MEDICAL_EMERGENCY','UNDETERMINED')
                     NOT NULL DEFAULT 'UNDETERMINED',
  alert_status     ENUM('PENDING','ACTIVE','CLOSED') NOT NULL DEFAULT 'PENDING',
  checkin_time     TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
  closed_at        TIMESTAMP NULL,
  remarks          TEXT NULL,
  updated_at       TIMESTAMP DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  CONSTRAINT fk_alert_hospital FOREIGN KEY (hospital_id)
    REFERENCES HOSPITAL(hospital_id) ON DELETE SET NULL,
  CONSTRAINT fk_alert_reporter FOREIGN KEY (reporter_user_id)
    REFERENCES PUBLIC_USER(user_id) ON DELETE SET NULL,
  CONSTRAINT fk_alert_aed FOREIGN KEY (nearest_aed_id)
    REFERENCES AED_LOCATION(aed_id) ON DELETE SET NULL,
  CONSTRAINT ck_alert_lat CHECK (latitude  BETWEEN -90  AND 90),
  CONSTRAINT ck_alert_lng CHECK (longitude BETWEEN -180 AND 180),
  KEY idx_alert_board (alert_status, checkin_time),
  KEY idx_alert_hospital (hospital_id, alert_status)
) ENGINE=InnoDB;

-- ---------------------------------------------------------------------
-- 5. DISPATCH_LOG — append-style operational record per alert
-- ---------------------------------------------------------------------
CREATE TABLE DISPATCH_LOG (
  dispatch_id        INT AUTO_INCREMENT PRIMARY KEY,
  alert_id           INT NOT NULL,
  handled_by_staff_id INT NULL,
  ambulance_unit     VARCHAR(40) NOT NULL,
  dispatch_status    ENUM('DISPATCHED','EN_ROUTE','ARRIVED','CLOSED') NOT NULL,
  dispatch_time      TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
  arrival_time       DATETIME NULL,
  action_notes       TEXT NULL,
  CONSTRAINT fk_dispatch_alert FOREIGN KEY (alert_id)
    REFERENCES EMERGENCY_ALERT(alert_id) ON DELETE CASCADE,
  CONSTRAINT fk_dispatch_staff FOREIGN KEY (handled_by_staff_id)
    REFERENCES HOSPITAL_STAFF(user_id) ON DELETE SET NULL,
  KEY idx_dispatch_alert (alert_id, dispatch_status)
) ENGINE=InnoDB;

-- ---------------------------------------------------------------------
-- 6. AUDIT_TRAIL — append-only. actor_user_id is NULL for failed or
--    unauthenticated events, so rejections can be recorded.
-- ---------------------------------------------------------------------
CREATE TABLE AUDIT_TRAIL (
  audit_id         BIGINT AUTO_INCREMENT PRIMARY KEY,
  actor_user_id    INT NULL,
  actor_label      VARCHAR(60) NULL,
  action_type      ENUM('AUTH_SUCCESS','AUTH_FAILED','ALERT_RECEIVED','ALERT_VIEWED',
                        'DISPATCH_UPDATED','LOCATION_CREATED','LOCATION_UPDATED',
                        'LOCATION_DELETED','CONFIG_UPDATED','AED_SYNC_RUN',
                        'USER_MODIFIED','AUDIT_VIEWED','ACCESS_DENIED') NOT NULL,
  target_table     VARCHAR(50)  NULL,
  target_record_id INT          NULL,
  action_details   TEXT         NULL,
  ip_address       VARCHAR(45)  NULL,
  logged_at        TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
  CONSTRAINT fk_audit_actor FOREIGN KEY (actor_user_id)
    REFERENCES SYSTEM_USER(user_id) ON DELETE SET NULL,
  KEY idx_audit_time (logged_at),
  KEY idx_audit_actor (actor_user_id),
  KEY idx_audit_action (action_type)
) ENGINE=InnoDB;

-- ---------------------------------------------------------------------
-- 7. SYSTEM_CONFIG — every API / integration / app setting as data.
--    No API key, base URL, timeout or hostname is hardcoded in PHP.
--    value_type SECRET rows hold base64(nonce || secretbox) ciphertext;
--    the key itself lives in /etc/aedfinder/config.key, never in the DB.
--    is_public=1 rows are safe to expose to the Android app via
--    GET /api/bootstrap.
-- ---------------------------------------------------------------------
CREATE TABLE SYSTEM_CONFIG (
  config_id    INT AUTO_INCREMENT PRIMARY KEY,
  config_group ENUM('APP','API','AED_SOURCE','MAP','NOTIFY','SECURITY','DEMO') NOT NULL,
  config_key   VARCHAR(80) NOT NULL,
  config_value TEXT NULL,
  value_type   ENUM('STRING','INT','BOOL','JSON','SECRET') NOT NULL DEFAULT 'STRING',
  is_public    TINYINT(1) NOT NULL DEFAULT 0,
  description  VARCHAR(255) NULL,
  updated_by   INT NULL,
  updated_at   TIMESTAMP DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  CONSTRAINT fk_config_user FOREIGN KEY (updated_by)
    REFERENCES SYSTEM_USER(user_id) ON DELETE SET NULL,
  UNIQUE KEY uq_config_key (config_key),
  KEY idx_config_group (config_group),
  KEY idx_config_public (is_public)
) ENGINE=InnoDB;

-- ---------------------------------------------------------------------
-- 8. Least-privilege runtime account — see db/grants.sql
--
--    DO NOT write this as "GRANT SELECT, INSERT, UPDATE, DELETE ON
--    aedfinder.*" followed by "REVOKE UPDATE, DELETE ON
--    aedfinder.AUDIT_TRAIL". That looks right and does nothing: MySQL and
--    MariaDB combine privileges additively across levels, so a table-level
--    REVOKE cannot subtract from an already-granted database-level right.
--    The app user keeps UPDATE and DELETE on AUDIT_TRAIL and the
--    append-only claim in the report becomes false.
--
--    Verified on MariaDB 11.4: with the database-level grant in place,
--    UPDATE AUDIT_TRAIL and DELETE FROM AUDIT_TRAIL both succeeded.
--
--    The working recipe grants per table, never on aedfinder.*, and gives
--    AUDIT_TRAIL only SELECT and INSERT. db/grants.sql holds it.
-- ---------------------------------------------------------------------

-- =====================================================================
-- 9. Proximity — computed in the database, never in the Android app.
--    Bounding box first (uses idx_aed_geo), then Haversine.
--    Fallback to a widened box is handled by the caller.
-- =====================================================================
DELIMITER $$

CREATE PROCEDURE sp_nearest_aed (
  IN p_lat   DECIMAL(10,8),
  IN p_lng   DECIMAL(11,8),
  IN p_limit INT,
  IN p_box   DECIMAL(10,8)
)
BEGIN
  SELECT
    aed_id, hospital_id, location_name, building_name, building_floor,
    latitude, longitude, operational_status,
    ROUND(6371 * 2 * ASIN(SQRT(
      POW(SIN(RADIANS(p_lat - latitude) / 2), 2) +
      COS(RADIANS(p_lat)) * COS(RADIANS(latitude)) *
      POW(SIN(RADIANS(p_lng - longitude) / 2), 2)
    )), 3) AS distance_km
  FROM AED_LOCATION
  WHERE operational_status = 'AVAILABLE'
    AND is_active = 1
    AND latitude  BETWEEN p_lat - p_box AND p_lat + p_box
    AND longitude BETWEEN p_lng - p_box AND p_lng + p_box
  ORDER BY distance_km
  LIMIT p_limit;
END$$

DELIMITER ;

-- =====================================================================
-- 10. Portal read model for the live alert board (UC_06)
-- =====================================================================
CREATE OR REPLACE VIEW v_alert_board AS
SELECT
  e.alert_id,
  e.incident_type,
  e.alert_status,
  e.checkin_time,
  e.latitude,
  e.longitude,
  e.accuracy_m,
  e.closed_at,
  e.reporter_user_id,
  e.hospital_id,
  h.hospital_name,
  COALESCE(u.full_name, 'Guest bystander') AS reporter_name,
  COALESCE(u.phone_number, e.reporter_phone) AS reporter_phone,
  a.location_name  AS nearest_aed_name,
  a.building_floor AS nearest_aed_floor,
  e.nearest_aed_id,
  (SELECT d.dispatch_status FROM DISPATCH_LOG d
     WHERE d.alert_id = e.alert_id
     ORDER BY d.dispatch_time DESC LIMIT 1) AS latest_dispatch_status,
  (SELECT d.ambulance_unit FROM DISPATCH_LOG d
     WHERE d.alert_id = e.alert_id
     ORDER BY d.dispatch_time DESC LIMIT 1) AS ambulance_unit
FROM EMERGENCY_ALERT e
LEFT JOIN HOSPITAL      h ON h.hospital_id = e.hospital_id
LEFT JOIN SYSTEM_USER   u ON u.user_id     = e.reporter_user_id
LEFT JOIN AED_LOCATION  a ON a.aed_id      = e.nearest_aed_id;

-- =====================================================================
-- 11. AUDIT_TRAIL immutability, enforced in the engine
--
--     db/grants.sql already denies UPDATE and DELETE to the application
--     account. These triggers are the second lock: they also stop an
--     administrator who connects as root from quietly rewriting history,
--     so "append-only" survives a privileged mistake and not just an
--     ordinary one. Deleting the triggers is still possible as root —
--     this is tamper-evidence, not tamper-proofing — but it is no longer
--     a single UPDATE away.
-- =====================================================================
DELIMITER $$

CREATE TRIGGER trg_audit_trail_no_update
BEFORE UPDATE ON AUDIT_TRAIL
FOR EACH ROW
BEGIN
  SIGNAL SQLSTATE '45000'
    SET MESSAGE_TEXT = 'AUDIT_TRAIL is append-only: UPDATE is not permitted.';
END$$

CREATE TRIGGER trg_audit_trail_no_delete
BEFORE DELETE ON AUDIT_TRAIL
FOR EACH ROW
BEGIN
  SIGNAL SQLSTATE '45000'
    SET MESSAGE_TEXT = 'AUDIT_TRAIL is append-only: DELETE is not permitted.';
END$$

DELIMITER ;

-- #####################################################################
-- SECTION 2 OF 2 - DEMONSTRATION DATA  (db/seed.sql, unmodified)
-- #####################################################################
-- =====================================================================
-- AEDFinder — seed data for development and demonstration
-- Run after schema.sql:  mariadb aedfinder < db/seed.sql
--
-- Intended for a FRESH database. It assumes user_id 1-3, hospital_id 1-2
-- and alert_id 1-6, so re-running it on a populated database will either
-- duplicate rows or fail on unique keys. Rebuild the schema to reseed.
--
-- Every coordinate below is distinct on purpose. The Figma prototype
-- sent 6.4631,100.5064 for every alert, which a marker will test.
-- =====================================================================

USE aedfinder;

-- ---------------------------------------------------------------------
-- Hospitals
-- ---------------------------------------------------------------------
INSERT INTO HOSPITAL (hospital_name, district, contact_no) VALUES
  ('UUM Health Centre (Pusat Kesihatan Universiti)', 'Kubang Pasu', '04-928-4000'),
  ('Hospital Sultanah Bahiyah',                      'Kota Setar', '04-730-3333');

-- ---------------------------------------------------------------------
-- Users
-- password_hash is intentionally NULL: generate real hashes with
--   php -r "echo password_hash('123456', PASSWORD_DEFAULT), PHP_EOL;"
-- then:  UPDATE SYSTEM_USER SET password_hash='<hash>' WHERE email='...';
-- ---------------------------------------------------------------------
INSERT INTO SYSTEM_USER (full_name, email, phone_number, password_hash, user_role) VALUES
  ('Ahmad Hakimi',    'admin@aedfinder.local', '+60123456701', NULL, 'ADMIN'),
  ('Dr. Amina Rahman','staff@aedfinder.local', '+60123456702', NULL, 'STAFF'),
  ('Nurul Izzah',     'public@aedfinder.local','+60123456703', NULL, 'PUBLIC');

INSERT INTO SYSTEM_ADMIN (user_id, admin_level, access_scope)
  SELECT user_id, 'SUPER', 'ALL' FROM SYSTEM_USER WHERE email = 'admin@aedfinder.local';

INSERT INTO HOSPITAL_STAFF (user_id, hospital_id, staff_badge_no, department, shift_status)
  SELECT u.user_id, h.hospital_id, 'UUM-ED-014', 'Emergency Department', 'ON'
  FROM SYSTEM_USER u, HOSPITAL h
  WHERE u.email = 'staff@aedfinder.local'
    AND h.hospital_name LIKE 'UUM Health Centre%';

INSERT INTO PUBLIC_USER (user_id, emergency_contact, blood_type, medical_notes)
  SELECT user_id, '+60199887766', 'O+', 'No known allergies'
  FROM SYSTEM_USER WHERE email = 'public@aedfinder.local';

-- ---------------------------------------------------------------------
-- AED registry — campus network (matches the locations used in the
-- Figma prototype so the demo and the design agree)
-- ---------------------------------------------------------------------
INSERT INTO AED_LOCATION
  (hospital_id, managed_by_admin_id, source, location_name, building_name, building_floor,
   latitude, longitude, operational_status)
SELECT
  (SELECT hospital_id FROM HOSPITAL WHERE hospital_name LIKE 'UUM Health Centre%'),
  (SELECT user_id FROM SYSTEM_USER WHERE email = 'admin@aedfinder.local'),
  'MANUAL', t.location_name, t.building_name, t.building_floor,
  t.latitude, t.longitude, t.operational_status
FROM (
  SELECT 'Main Library'        AS location_name, 'Sultanah Bahiyah Library' AS building_name,
         'Ground floor · Main entrance' AS building_floor,
         6.4631 AS latitude, 100.5064 AS longitude, 'AVAILABLE' AS operational_status
  UNION ALL SELECT 'University Health Centre', 'University Health Centre',
         'Level 1 · Reception', 6.4598, 100.5042, 'AVAILABLE'
  UNION ALL SELECT 'Student Centre', 'Student Affairs Building',
         'Ground floor · Lobby', 6.4652, 100.5081, 'IN_USE'
  UNION ALL SELECT 'School of Computing', 'Academic Building',
         'Level 2 · Room 204', 6.4671, 100.5103, 'MAINT'
  UNION ALL SELECT 'Sports Complex', 'UUM Sports Centre',
         'Ground floor · Entrance', 6.4610, 100.5092, 'AVAILABLE'
  UNION ALL SELECT 'Changlun Gate Security Post', 'Perimeter',
         'Gate house', 6.4488, 100.4276, 'AVAILABLE'
) AS t;

-- ---------------------------------------------------------------------
-- SYSTEM_CONFIG — every API and integration setting as data
-- Grouped by config_group. is_public=1 rows are exposed to the app
-- through GET /api/bootstrap; SECRET rows are ciphertext at rest.
-- ---------------------------------------------------------------------
INSERT INTO SYSTEM_CONFIG (config_group, config_key, config_value, value_type, is_public, description) VALUES
  ('APP',        'app.name',                  'AEDFinder',                 'STRING', 1, 'Product name shown in the app and portal'),
  ('APP',        'app.version',               '1.0.0',                     'STRING', 1, 'Client version reported on bootstrap'),
  ('APP',        'app.support_phone',         '+60800000000',              'STRING', 1, 'Support line shown in Settings'),
  ('APP',        'app.timezone',              'Asia/Kuala_Lumpur',         'STRING', 1, 'IANA zone used to render timestamps in the portal'),

  ('API',        'api.base_url',              'https://aedfinder.example',  'STRING', 1, 'Public API origin the Android app calls'),
  ('API',        'api.timeout_ms',            '8000',                      'INT',    1, 'Client-side request timeout'),
  ('API',        'api.rate_limit_per_min',    '60',                        'INT',    0, 'Requests per token per minute, enforced in PHP'),
  ('API',        'api.token_ttl_min',         '480',                       'INT',    0, 'Bearer token lifetime'),
  ('API',        'api.min_accuracy_m',        '100',                       'INT',    0, 'Reject fixes worse than this accuracy'),
  ('API',        'api.alert_rate_limit_min',  '3',                         'INT',    0, 'Max SOS submissions per phone per 10 minutes'),

  ('AED_SOURCE', 'aed.source_mode',           'HYBRID',                    'STRING', 0, 'MANUAL | API | HYBRID — who owns the registry'),
  ('AED_SOURCE', 'aed.external.enabled',      'false',                     'BOOL',   0, 'Master switch for external AED sync'),
  ('AED_SOURCE', 'aed.external.base_url',     '',                          'STRING', 0, 'Upstream AED service base URL'),
  ('AED_SOURCE', 'aed.external.path',         '/v1/aed',                   'STRING', 0, 'Path of the AED list endpoint'),
  ('AED_SOURCE', 'aed.external.api_key',      '',                          'SECRET', 0, 'Upstream API key / bearer token'),
  ('AED_SOURCE', 'aed.external.auth_header',  'Authorization',             'STRING', 0, 'Header name the upstream expects'),
  ('AED_SOURCE', 'aed.external.sync_interval_min', '60',                   'INT',    0, 'systemd timer interval for the pull job'),
  ('AED_SOURCE', 'aed.external.last_run_at',  '',                          'STRING', 0, 'Written by the sync job on each attempt'),
  ('AED_SOURCE', 'aed.external.last_result',  '',                          'STRING', 0, 'ok | error message from the last sync'),

  -- NOTE the {y}/{x} order: Esri serves tiles as z/y/x, not z/x/y like
  -- the OSM scheme. Swapping it silently produces a map of the wrong place.
  ('MAP',        'map.tile_url',              'https://server.arcgisonline.com/ArcGIS/rest/services/World_Street_Map/MapServer/tile/{z}/{y}/{x}','STRING',1,'Raster tile template (demo use, attribution required)'),
  ('MAP',        'map.attribution',           'Tiles © Esri — Esri, HERE, Garmin, © OpenStreetMap contributors','STRING',1,'Required attribution string, rendered by the map'),
  ('MAP',        'map.default_lat',           '6.4631',                    'STRING', 1, 'Map centre when no fix is available'),
  ('MAP',        'map.default_lng',           '100.5064',                  'STRING', 1, 'Map centre when no fix is available'),
  ('MAP',        'map.default_zoom',          '16',                        'INT',    1, 'Initial zoom level'),

  ('NOTIFY',     'notify.emergency_number',   '999',                       'STRING', 1, 'Fallback dial number'),
  ('NOTIFY',     'notify.sms.enabled',        'false',                     'BOOL',   0, 'Optional SMS channel; never on the demo path'),
  ('NOTIFY',     'notify.sms.endpoint',       '',                          'STRING', 0, 'SMS gateway endpoint'),
  ('NOTIFY',     'notify.sms.api_key',        '',                          'SECRET', 0, 'SMS gateway credential'),

  ('SECURITY',   'security.session_ttl_min',  '30',                        'INT',    0, 'Portal session idle timeout'),
  ('SECURITY',   'security.max_login_attempts','5',                        'INT',    0, 'Failed logins before temporary lock'),
  ('SECURITY',   'security.tunnel_hostname',  '',                          'STRING', 0, 'cloudflared public hostname'),
  ('SECURITY',   'security.trusted_proxy_ip', '127.0.0.1',                 'STRING', 0, 'Only proxy allowed to set X-Forwarded-For'),

  ('DEMO',       'demo.simulate_location',    'false',                     'BOOL',   0, 'Force a fixed location — prototype only'),
  ('DEMO',       'demo.simulate_failure',     'false',                     'BOOL',   0, 'Force network failure for exceptional-flow demos'),
  ('DEMO',       'demo.default_hospital_id',  '1',                         'INT',    0, 'Hospital assigned when the app sends no hospital');

-- ---------------------------------------------------------------------
-- Demonstration alerts — six rows, six distinct coordinates
-- ---------------------------------------------------------------------
INSERT INTO EMERGENCY_ALERT
  (hospital_id, reporter_user_id, reporter_phone, nearest_aed_id, latitude, longitude,
   accuracy_m, incident_type, alert_status, checkin_time, remarks)
VALUES
  (1, 3,    NULL,         1, 6.4631, 100.5064, 12, 'CARDIAC_ARREST',      'PENDING', NOW() - INTERVAL 8 MINUTE, 'Bystander, unresponsive adult'),
  (1, NULL, '+60123400002',3, 6.4650, 100.5079, 25, 'UNRESPONSIVE',       'ACTIVE',  NOW() - INTERVAL 26 MINUTE, 'Guest reporter, no account'),
  (1, NULL, '+60123400003',5, 6.4610, 100.5092, 18, 'MEDICAL_EMERGENCY',  'CLOSED',  NOW() - INTERVAL 3 HOUR,    'Recovered before arrival'),
  (1, 3,    NULL,         2, 6.4598, 100.5042,  9, 'CARDIAC_ARREST',      'ACTIVE',  NOW() - INTERVAL 40 MINUTE, NULL),
  (2, NULL, '+60123400004',2, 6.4590, 100.5035, 40, 'UNDETERMINED',       'CLOSED',  NOW() - INTERVAL 6 HOUR,    'SOS pressed in error'),
  (1, NULL, '+60123400005',4, 6.4671, 100.5103, 15, 'UNRESPONSIVE',       'CLOSED',  NOW() - INTERVAL 9 HOUR,    NULL);

INSERT INTO DISPATCH_LOG (alert_id, handled_by_staff_id, ambulance_unit, dispatch_status, dispatch_time, arrival_time, action_notes)
VALUES
  (2, 2, 'AMB-01', 'EN_ROUTE',   NOW() - INTERVAL 22 MINUTE, NULL, 'Unit dispatched from UUM Health Centre'),
  (3, 2, 'AMB-02', 'CLOSED',     NOW() - INTERVAL 170 MINUTE, NOW() - INTERVAL 160 MINUTE, 'Patient declined transport'),
  (4, 2, 'AMB-03', 'DISPATCHED', NOW() - INTERVAL 35 MINUTE, NULL, 'Cardiac protocol initiated'),
  (6, 2, 'AMB-01', 'CLOSED',     NOW() - INTERVAL 520 MINUTE, NOW() - INTERVAL 505 MINUTE, 'Handover complete');

-- ---------------------------------------------------------------------
-- Audit history — including a failed login, to prove the trail can
-- record events that have no authenticated actor.
-- ---------------------------------------------------------------------
INSERT INTO AUDIT_TRAIL (actor_user_id, actor_label, action_type, target_table, target_record_id, action_details, ip_address)
VALUES
  (1,    NULL,            'AUTH_SUCCESS',    'SYSTEM_USER', 1, 'Portal login', '203.0.113.24'),
  (NULL, 'unknown@x.test','AUTH_FAILED',     'SYSTEM_USER', NULL, 'Invalid credentials', '198.51.100.7'),
  (NULL, 'android-token', 'ALERT_RECEIVED',  'EMERGENCY_ALERT', 1, 'Guest SOS via API', '203.0.113.88'),
  (2,    NULL,            'DISPATCH_UPDATED','EMERGENCY_ALERT', 2, 'AMB-01 EN_ROUTE', '203.0.113.24'),
  (1,    NULL,            'LOCATION_UPDATED','AED_LOCATION', 4, 'Status set to MAINT', '203.0.113.24'),
  (NULL, 'unknown@x.test','ACCESS_DENIED',   'SYSTEM_ADMIN', NULL, 'Non-admin requested /portal/audit', '198.51.100.7');
