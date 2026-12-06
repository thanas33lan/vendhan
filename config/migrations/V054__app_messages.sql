-- V054 Messages to app / website users (includes/app_messages.php), phone push through Firebase (includes/fcm.php),
-- the software provider's messages to every shop (includes/owner_messages.php) and app reviews (testimonials).

-- A message written on this shop (admin → its users) or brought in from the software provider (owner_id set).
CREATE TABLE IF NOT EXISTS app_messages (
  id          INT AUTO_INCREMENT PRIMARY KEY,
  kind        VARCHAR(20) NOT NULL DEFAULT 'message',   -- message | update (a new app version)
  title       VARCHAR(150) DEFAULT NULL,
  body        TEXT,
  file_name   VARCHAR(150) DEFAULT NULL,
  file_mime   VARCHAR(80)  DEFAULT NULL,
  file_size   INT NOT NULL DEFAULT 0,
  file_data   MEDIUMBLOB,                               -- photo (JPEG) or file, private: served only to its readers
  sent_by     INT DEFAULT NULL,                          -- users.id here; NULL = the software provider
  from_name   VARCHAR(100) DEFAULT NULL,
  owner_id    INT DEFAULT NULL,                          -- the provider's message id (owner_messages.id on the licence server)
  created_at  DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  INDEX (owner_id), INDEX (sent_by)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

-- Who gets it, and when it reached the phone / was opened (on the app or the website).
CREATE TABLE IF NOT EXISTS app_message_to (
  message_id   INT NOT NULL,
  user_id      INT NOT NULL,
  pushed_at    DATETIME DEFAULT NULL,
  delivered_at DATETIME DEFAULT NULL,
  read_at      DATETIME DEFAULT NULL,
  reported_at  DATETIME DEFAULT NULL,                    -- provider's messages: delivered / read told back to the provider
  PRIMARY KEY (message_id, user_id),
  INDEX (user_id, read_at)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

-- The phone's push address (Firebase) and what the app told about itself.
ALTER TABLE mobile_tokens
  ADD COLUMN fcm_token   VARCHAR(255) DEFAULT NULL,
  ADD COLUMN push_on     TINYINT(1) NOT NULL DEFAULT 0,
  ADD COLUMN app_version VARCHAR(20) DEFAULT NULL,
  ADD COLUMN app_base    VARCHAR(190) DEFAULT NULL;

-- Licence server only (empty elsewhere): the provider's messages to shops, who received / read them,
-- each shop's app users as last reported, and app reviews waiting for approval.
CREATE TABLE IF NOT EXISTS owner_messages (
  id          INT AUTO_INCREMENT PRIMARY KEY,
  kind        VARCHAR(20) NOT NULL DEFAULT 'message',
  title       VARCHAR(150) DEFAULT NULL,
  body        TEXT,
  file_name   VARCHAR(150) DEFAULT NULL,
  file_mime   VARCHAR(80)  DEFAULT NULL,
  file_size   INT NOT NULL DEFAULT 0,
  file_data   MEDIUMBLOB,
  sent_by     INT DEFAULT NULL,
  status      VARCHAR(10) NOT NULL DEFAULT 'sent',        -- 'draft' = made by itself (a release, a general notice): waits for the owner to edit + approve
  source      VARCHAR(60) DEFAULT NULL,                   -- what made a draft, e.g. 'release:1.28.0' (one draft per release)
  audience    VARCHAR(10) NOT NULL DEFAULT 'all',         -- 'all' = every user of each company · 'admins' = its admins
  created_at  DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  sent_at     DATETIME DEFAULT NULL,
  UNIQUE KEY uq_owner_msg_source (source)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

CREATE TABLE IF NOT EXISTS owner_message_to (
  message_id  INT NOT NULL,
  thread_id   INT NOT NULL,                              -- support_threads.id = the shop
  user_ids    TEXT,                                      -- "admins" (JSON) = the company's admins only; NULL = all its users
  fetched_at  DATETIME DEFAULT NULL,
  PRIMARY KEY (message_id, thread_id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

CREATE TABLE IF NOT EXISTS owner_message_status (
  message_id   INT NOT NULL,
  thread_id    INT NOT NULL,
  user_id      INT NOT NULL,
  delivered_at DATETIME DEFAULT NULL,
  read_at      DATETIME DEFAULT NULL,
  PRIMARY KEY (message_id, thread_id, user_id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

CREATE TABLE IF NOT EXISTS owner_app_users (
  thread_id    INT NOT NULL,
  user_id      INT NOT NULL,
  name         VARCHAR(100) NOT NULL,
  role         VARCHAR(30) DEFAULT NULL,
  has_app      TINYINT(1) NOT NULL DEFAULT 0,
  push_on      TINYINT(1) NOT NULL DEFAULT 0,
  app_version  VARCHAR(20) DEFAULT NULL,
  app_seen_at  DATETIME DEFAULT NULL,
  updated_at   DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  PRIMARY KEY (thread_id, user_id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

CREATE TABLE IF NOT EXISTS app_reviews (
  id           INT AUTO_INCREMENT PRIMARY KEY,
  thread_id    INT DEFAULT NULL,                         -- the shop (NULL = the licence server's own shop)
  shop         VARCHAR(150) DEFAULT NULL,
  user_name    VARCHAR(100) DEFAULT NULL,
  city         VARCHAR(80) DEFAULT NULL,
  rating       TINYINT NOT NULL,
  comment      TEXT,
  app_version  VARCHAR(20) DEFAULT NULL,
  status       VARCHAR(10) NOT NULL DEFAULT 'pending',   -- pending | approved | hidden
  created_at   DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  decided_at   DATETIME DEFAULT NULL,
  INDEX (status)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

-- Sending messages to the shop's own users: Admin yes, Staff off until the admin switches it on.
INSERT IGNORE INTO permissions (perm, module, module_label, module_icon, label, description, kind, pages, sort) VALUES
  ('messages.send', 'settings', 'Settings', 'bi-sliders', 'Send messages to users', 'Text, photo or file to the shop''s users on the app and the website, with who is online', 'action', 'admin/messages/send.php', 1205);
INSERT IGNORE INTO role_permissions (role_id, perm, allowed)
SELECT r.id, p.perm, 0 FROM roles r JOIN permissions p ON p.perm = 'messages.send' WHERE r.slug = 'staff';
