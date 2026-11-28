-- V029 Licence server only: support chat for EVERY customer copy, also Demo copies without a licence key.
-- A conversation (support_threads) belongs to one copy (its install id); the copy proves it with a secret it made
-- itself (only its hash is kept here). A licensed copy's conversation is also linked to its key.
-- Messages (licence_messages, V028) now belong to a conversation; key_id stays for the old rows.
CREATE TABLE IF NOT EXISTS support_threads (
  id           INT AUTO_INCREMENT PRIMARY KEY,
  install_id   CHAR(32) NOT NULL UNIQUE,
  secret_hash  CHAR(64) DEFAULT NULL,                -- sha256 of the copy's support secret
  key_id       INT DEFAULT NULL,                     -- the licence key the copy uses (if any)
  company      VARCHAR(150) DEFAULT NULL,
  contact      VARCHAR(100) DEFAULT NULL,            -- who wrote last (user name)
  phone        VARCHAR(30) DEFAULT NULL,
  app_url      VARCHAR(190) DEFAULT NULL,            -- where the copy runs (the server tells it about replies)
  edition      VARCHAR(20) DEFAULT NULL,
  created_at   DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  last_seen_at DATETIME DEFAULT NULL,
  last_ip      VARCHAR(45) DEFAULT NULL,
  INDEX (key_id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

ALTER TABLE licence_messages
  MODIFY key_id INT DEFAULT NULL,
  ADD COLUMN thread_id INT DEFAULT NULL AFTER key_id,
  ADD INDEX (thread_id, id);

-- the conversations so far (they were per licence key)
INSERT IGNORE INTO support_threads (install_id, key_id, company, app_url, edition, created_at, last_seen_at)
SELECT k.used_install_id, k.id, k.used_company, k.used_host, k.edition, MIN(m.created_at), k.last_seen_at
FROM licence_messages m JOIN licence_keys k ON k.id = m.key_id
WHERE k.used_install_id IS NOT NULL
GROUP BY k.id, k.used_install_id, k.used_company, k.used_host, k.edition, k.last_seen_at;

UPDATE licence_messages m JOIN support_threads t ON t.key_id = m.key_id SET m.thread_id = t.id WHERE m.thread_id IS NULL;
