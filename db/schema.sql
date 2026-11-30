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
