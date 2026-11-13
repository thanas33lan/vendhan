-- Photo-based purchase bill entry: one row per uploaded supplier bill photo.
-- Nothing in purchases / items / stock changes until the draft is confirmed.
CREATE TABLE IF NOT EXISTS purchase_bill_drafts (
  id             BIGINT AUTO_INCREMENT PRIMARY KEY,
  image_file     VARCHAR(80)  NOT NULL,            -- random file name inside BILL_STORAGE_DIR
  image_sha256   CHAR(64)     NOT NULL,
  status         ENUM('uploaded','extracted','failed','saved','discarded') NOT NULL DEFAULT 'uploaded',
  extracted_json MEDIUMTEXT   DEFAULT NULL,        -- normalised extraction result
  error          VARCHAR(400) DEFAULT NULL,        -- user-facing extraction error
  purchase_id    BIGINT       DEFAULT NULL,        -- set when confirmed and saved
  created_by     INT          DEFAULT NULL,
  created_at     DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  updated_at     DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  INDEX (status), INDEX (purchase_id), INDEX (image_sha256)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;
