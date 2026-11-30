-- =====================================================================
-- AEDFinder — least-privilege runtime account
--
--   mariadb -u root -p < db/grants.sql
--
-- Replace the password first, and keep it out of shell history by
-- running this file from the client rather than typing -e on the
-- command line.
--
-- WHY THIS FILE EXISTS IN THIS SHAPE
--
-- The obvious version is wrong:
--
--   GRANT SELECT, INSERT, UPDATE, DELETE ON aedfinder.* TO 'aed_app'@...;
--   GRANT SELECT, INSERT ON aedfinder.AUDIT_TRAIL TO 'aed_app'@...;
--   REVOKE UPDATE, DELETE ON aedfinder.AUDIT_TRAIL FROM 'aed_app'@...;
--
-- MySQL and MariaDB merge privileges additively across scope levels.
-- A table-level grant adds to the database-level grant; a table-level
-- REVOKE can only take away a table-level grant, of which there was
-- none. The net effect is that 'aed_app' keeps UPDATE and DELETE on
-- AUDIT_TRAIL and the append-only property silently does not hold.
--
-- Confirmed on MariaDB 11.4.13: with that sequence applied,
--   UPDATE AUDIT_TRAIL SET action_details='tampered' WHERE audit_id=1;
--   DELETE FROM AUDIT_TRAIL WHERE audit_id=1;
-- both completed without error as 'aed_app'.
--
-- The fix is to never grant on `aedfinder.*`. Grant per table, and give
-- AUDIT_TRAIL only SELECT and INSERT. schema.sql section 11 adds
-- triggers that also stop a root-level UPDATE, so the guarantee does not
-- rest on the grant alone.
--
-- The password below is a development placeholder. On the server, set a
-- generated one and mirror it into /etc/aedfinder/db.php (mode 0600).
-- =====================================================================

-- Local development uses the loopback identity. On the Debian server the
-- account is 'aed_app'@'127.0.0.1' only; MariaDB resolves a loopback TCP
-- connection back to 'localhost', so create both identities or set
-- skip-name-resolve = 1 in 50-server.cnf. Leaving one out produces
-- "Access denied" that looks like a wrong password.
DROP USER IF EXISTS 'aed_app'@'127.0.0.1';
DROP USER IF EXISTS 'aed_app'@'localhost';

CREATE USER 'aed_app'@'127.0.0.1' IDENTIFIED BY 'aed_local_dev_2026';
CREATE USER 'aed_app'@'localhost' IDENTIFIED BY 'aed_local_dev_2026';

-- Operational tables: the application genuinely reads and writes these.
GRANT SELECT, INSERT, UPDATE, DELETE ON aedfinder.HOSPITAL        TO 'aed_app'@'127.0.0.1';
GRANT SELECT, INSERT, UPDATE, DELETE ON aedfinder.SYSTEM_USER     TO 'aed_app'@'127.0.0.1';
GRANT SELECT, INSERT, UPDATE, DELETE ON aedfinder.PUBLIC_USER     TO 'aed_app'@'127.0.0.1';
GRANT SELECT, INSERT, UPDATE, DELETE ON aedfinder.HOSPITAL_STAFF  TO 'aed_app'@'127.0.0.1';
GRANT SELECT, INSERT, UPDATE, DELETE ON aedfinder.SYSTEM_ADMIN    TO 'aed_app'@'127.0.0.1';
GRANT SELECT, INSERT, UPDATE, DELETE ON aedfinder.API_TOKEN       TO 'aed_app'@'127.0.0.1';
GRANT SELECT, INSERT, UPDATE, DELETE ON aedfinder.AED_LOCATION    TO 'aed_app'@'127.0.0.1';
GRANT SELECT, INSERT, UPDATE, DELETE ON aedfinder.EMERGENCY_ALERT TO 'aed_app'@'127.0.0.1';
GRANT SELECT, INSERT, UPDATE, DELETE ON aedfinder.DISPATCH_LOG    TO 'aed_app'@'127.0.0.1';
GRANT SELECT, INSERT, UPDATE, DELETE ON aedfinder.SYSTEM_CONFIG   TO 'aed_app'@'127.0.0.1';

-- Read models.
GRANT SELECT ON aedfinder.v_alert_board TO 'aed_app'@'127.0.0.1';

-- The audit trail is append-only at the privilege layer: no UPDATE, no
-- DELETE, and this grant is never widened by a database-level GRANT.
GRANT SELECT, INSERT ON aedfinder.AUDIT_TRAIL TO 'aed_app'@'127.0.0.1';

-- Proximity is computed inside a stored procedure, so the app needs
-- EXECUTE on that one procedure and nothing else.
GRANT EXECUTE ON PROCEDURE aedfinder.sp_nearest_aed TO 'aed_app'@'127.0.0.1';

-- Mirror the same rights for the reverse-resolved loopback identity.
GRANT SELECT, INSERT, UPDATE, DELETE ON aedfinder.HOSPITAL        TO 'aed_app'@'localhost';
GRANT SELECT, INSERT, UPDATE, DELETE ON aedfinder.SYSTEM_USER     TO 'aed_app'@'localhost';
GRANT SELECT, INSERT, UPDATE, DELETE ON aedfinder.PUBLIC_USER     TO 'aed_app'@'localhost';
GRANT SELECT, INSERT, UPDATE, DELETE ON aedfinder.HOSPITAL_STAFF  TO 'aed_app'@'localhost';
GRANT SELECT, INSERT, UPDATE, DELETE ON aedfinder.SYSTEM_ADMIN    TO 'aed_app'@'localhost';
GRANT SELECT, INSERT, UPDATE, DELETE ON aedfinder.API_TOKEN       TO 'aed_app'@'localhost';
GRANT SELECT, INSERT, UPDATE, DELETE ON aedfinder.AED_LOCATION    TO 'aed_app'@'localhost';
GRANT SELECT, INSERT, UPDATE, DELETE ON aedfinder.EMERGENCY_ALERT TO 'aed_app'@'localhost';
GRANT SELECT, INSERT, UPDATE, DELETE ON aedfinder.DISPATCH_LOG    TO 'aed_app'@'localhost';
GRANT SELECT, INSERT, UPDATE, DELETE ON aedfinder.SYSTEM_CONFIG   TO 'aed_app'@'localhost';
GRANT SELECT ON aedfinder.v_alert_board TO 'aed_app'@'localhost';
GRANT SELECT, INSERT ON aedfinder.AUDIT_TRAIL TO 'aed_app'@'localhost';
GRANT EXECUTE ON PROCEDURE aedfinder.sp_nearest_aed TO 'aed_app'@'localhost';

FLUSH PRIVILEGES;

-- =====================================================================
-- PROOF (run these two as aed_app; both must fail)
--
--   UPDATE AUDIT_TRAIL SET action_details='tampered' WHERE audit_id=1;
--     ERROR 1142 (42000): UPDATE command denied to user 'aed_app'@...
--   DELETE FROM AUDIT_TRAIL WHERE audit_id=1;
--     ERROR 1142 (42000): DELETE command denied to user 'aed_app'@...
--
-- Then prove the trigger lock, which is what stops root:
--   UPDATE AUDIT_TRAIL SET action_details='tampered' WHERE audit_id=1;
--     ERROR 1644 (45000): AUDIT_TRAIL is append-only: UPDATE is not permitted.
--
-- That second pair is the screenshot for BR-09. The first pair alone only
-- proves you remembered to revoke; the second proves the rule is in the
-- engine.
-- =====================================================================
