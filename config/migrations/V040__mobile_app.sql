-- V040 Mobile app (Android). The app signs in with the shop's web address + username + password and gets a token;
-- every later call sends it (header X-Auth-Token). Tokens are stored hashed. Roles / edition rules are the web's.
CREATE TABLE IF NOT EXISTS mobile_tokens (
  id           INT AUTO_INCREMENT PRIMARY KEY,
  user_id      INT NOT NULL,
  token_hash   CHAR(64) NOT NULL UNIQUE,
  device       VARCHAR(100) NULL DEFAULT NULL,
  created_at   DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  last_used_at DATETIME NULL DEFAULT NULL,
  INDEX (user_id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

-- wrong passwords from the app, to slow down guessing (10 per 15 minutes per address)
CREATE TABLE IF NOT EXISTS mobile_login_fails (
  id  BIGINT AUTO_INCREMENT PRIMARY KEY,
  ip  VARCHAR(45) NOT NULL,
  at  DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  INDEX (ip, at)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

INSERT INTO permissions (perm, module, module_label, module_icon, label, description, kind, pages, sort) VALUES
  ('mobile.use', 'settings', 'Settings', 'bi-sliders', 'Use the mobile app', 'Sign in from the Android app (dashboard, customers, stock, purchases)', 'action', NULL, 1210)
ON DUPLICATE KEY UPDATE module = VALUES(module), module_label = VALUES(module_label), module_icon = VALUES(module_icon), label = VALUES(label),
  description = VALUES(description), kind = VALUES(kind), pages = VALUES(pages), sort = VALUES(sort);
