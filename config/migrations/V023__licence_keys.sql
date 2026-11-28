-- V023 Licence keys (used only on the licence server — the copy whose config/local.php holds LICENCE_SIGN_SECRET).
-- One row per key made in the licence manager (admin/licence/). A key is for one edition and works for one company:
-- the first copy that activates it uses it up (status used, used_* = who). Customer copies keep their licence in
-- settings (licence_token …) and never use this table.
CREATE TABLE IF NOT EXISTS licence_keys (
  id               INT AUTO_INCREMENT PRIMARY KEY,
  licence_key      VARCHAR(40) NOT NULL UNIQUE,                 -- VPRO-XXXXX-XXXXX-XXXXX-XXXXX / VENT-…
  edition          ENUM('professional','enterprise') NOT NULL,
  status           ENUM('new','used','revoked') NOT NULL DEFAULT 'new',
  for_name         VARCHAR(150) DEFAULT NULL,                   -- who it was made for (note)
  for_phone        VARCHAR(30) DEFAULT NULL,
  note             VARCHAR(255) DEFAULT NULL,
  created_by       INT DEFAULT NULL,
  created_at       DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  used_at          DATETIME DEFAULT NULL,
  used_company     VARCHAR(150) DEFAULT NULL,
  used_gstin       VARCHAR(20) DEFAULT NULL,
  used_phone       VARCHAR(30) DEFAULT NULL,
  used_install_id  CHAR(32) DEFAULT NULL,
  used_host        VARCHAR(190) DEFAULT NULL,
  used_ip          VARCHAR(45) DEFAULT NULL,
  last_try_at      DATETIME DEFAULT NULL,                       -- last refused try (wrong edition, already used …)
  last_try_company VARCHAR(150) DEFAULT NULL,
  INDEX (edition, status)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;
