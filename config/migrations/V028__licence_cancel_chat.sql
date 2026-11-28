-- V028 Licence server only: cancel a key at any time (also a used one, with a reason) and talk to the customer.
-- Customer copies check their key now and then (licence_api.php action=check); a cancelled key locks the copy and
-- opens its licence page, where the shop's admin can chat with the software provider (photos / PDFs too).
-- Files are kept in the database (file_data), so the nightly backup has them and no folder is needed.
ALTER TABLE licence_keys
  ADD COLUMN revoked_at     DATETIME DEFAULT NULL,
  ADD COLUMN revoked_reason VARCHAR(255) DEFAULT NULL,
  ADD COLUMN last_seen_at   DATETIME DEFAULT NULL;      -- last check from the copy that uses the key

CREATE TABLE IF NOT EXISTS licence_messages (
  id          INT AUTO_INCREMENT PRIMARY KEY,
  key_id      INT NOT NULL,
  sender      ENUM('customer','admin') NOT NULL,
  sender_name VARCHAR(100) DEFAULT NULL,
  body        TEXT DEFAULT NULL,
  file_name   VARCHAR(190) DEFAULT NULL,
  file_type   VARCHAR(100) DEFAULT NULL,
  file_size   INT DEFAULT NULL,
  file_data   MEDIUMBLOB DEFAULT NULL,
  created_at  DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  read_at     DATETIME DEFAULT NULL,                    -- read by the other side
  INDEX (key_id, id),
  CONSTRAINT fk_licence_msg_key FOREIGN KEY (key_id) REFERENCES licence_keys(id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;
