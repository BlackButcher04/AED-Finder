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
