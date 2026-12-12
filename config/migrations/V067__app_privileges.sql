-- V067 (app 1.49) Privileges per role for the mobile app alone: app_allowed = 0 → not in the app, the website as `allowed` says.
-- The app never gets more than the website. Everyone starts with what they have today.
ALTER TABLE role_permissions ADD COLUMN app_allowed TINYINT(1) NOT NULL DEFAULT 1 AFTER allowed;
