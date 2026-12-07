-- V058 (app 1.32) Profile + ID card, app lock set from the website, a "Mobile app" privilege group.
-- Profile: date of birth, blood group, phone, address, emergency contact and a unique ID number (<shop code>-<year>-<nnnn>,
-- given on the first save or when the ID card is opened; printable card with a QR at admin/profile.php?card=1).
ALTER TABLE users
  ADD COLUMN dob               DATE         NULL DEFAULT NULL,
  ADD COLUMN blood_group       VARCHAR(5)   NULL DEFAULT NULL,
  ADD COLUMN phone             VARCHAR(20)  NULL DEFAULT NULL,
  ADD COLUMN address           VARCHAR(255) NULL DEFAULT NULL,
  ADD COLUMN emergency_contact VARCHAR(120) NULL DEFAULT NULL,
  ADD COLUMN id_no             VARCHAR(30)  NULL DEFAULT NULL,
  -- App lock (Settings → Users): NULL = the default (on for every login); 0 = this login may switch it off on the phone
  ADD COLUMN applock_required  TINYINT(1)   NULL DEFAULT NULL,
  ADD COLUMN applock_bio       TINYINT(1)   NOT NULL DEFAULT 1,      -- may unlock with the fingerprint
  ADD COLUMN applock_reset_at  DATETIME     NULL DEFAULT NULL,       -- Reset PIN: phones set up before this ask for the password again
  ADD UNIQUE KEY uq_users_id_no (id_no);

-- Mobile app privileges in their own group on Settings → Roles & privileges
INSERT INTO permissions (perm, module, module_label, module_icon, label, description, kind, pages, sort) VALUES
  ('mobile.use',     'mobile', 'Mobile app', 'bi-phone', 'Use the mobile app', 'Sign in from the Android app — every screen in it follows this role''s other privileges', 'action', NULL, 1210),
  ('mobile.reports', 'mobile', 'Mobile app', 'bi-phone', 'Reports in the app', 'Sales, products, customers, suppliers, expenses — charts with details on a tap', 'action', NULL, 1211)
ON DUPLICATE KEY UPDATE module = VALUES(module), module_label = VALUES(module_label), module_icon = VALUES(module_icon), label = VALUES(label),
  description = VALUES(description), kind = VALUES(kind), pages = VALUES(pages), sort = VALUES(sort);

-- a role that may not open the Dashboard / Reports on the website starts without Reports in the app
INSERT IGNORE INTO role_permissions (role_id, perm, allowed)
SELECT r.id, 'mobile.reports', 0 FROM roles r
WHERE EXISTS (SELECT 1 FROM role_permissions d WHERE d.role_id = r.id AND d.allowed = 0 AND d.perm IN ('dashboard.view', 'reports.view'));
