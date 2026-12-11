-- V062 Route collection, phase 2: field work (docs/route-collection/phase-2-field-app.md, includes/route_visits.php).
--   route_days          a route user's working day: Start Day … End Day (auto End Day closes a day left open).
--   route_stops         the day's stops, made at Start Day from the route (planned = 0: an unplanned visit).
--   visits              check-in (GPS, distance, live selfie) … check-out (manual / auto) with the reasons asked:
--                       no collection (due > 0 and nothing collected) and delay (over the delay limit).
--                       reasons_done = 0: an automatic check-out still waits for its answers (asked when the app opens).
--   route_collections   money taken at a customer: cash / UPI / bank / cheque with a proof photo. Awaiting verification:
--                       NOT in the ledger until the admin verifies it (phase 3 makes the customer_payments row).
--   route_files         selfies, payment proofs, photos of a written acknowledgement (resized JPEG in the database).
--   quotation_files     voice orders and photos of a handwritten list on a quotation.
--   quotations          visit_id (taken at a visit), client_uuid (a retry from the phone never makes two),
--                       seen_at / seen_by (admin opened it: the route user can no longer change it).
-- Every row made on the phone carries a client_uuid (UNIQUE): sending it again returns the saved row.
CREATE TABLE IF NOT EXISTS route_days (
  id          BIGINT AUTO_INCREMENT PRIMARY KEY,
  user_id     INT NOT NULL,
  day         DATE NOT NULL,
  route_id    INT NULL DEFAULT NULL,                         -- NULL: no route (unplanned visits only)
  route_name  VARCHAR(100) NULL DEFAULT NULL,
  started_at  DATETIME NOT NULL,
  ended_at    DATETIME NULL DEFAULT NULL,
  auto_ended  TINYINT(1) NOT NULL DEFAULT 0,
  start_lat   DECIMAL(10,7) NULL DEFAULT NULL, start_lng DECIMAL(10,7) NULL DEFAULT NULL,
  end_lat     DECIMAL(10,7) NULL DEFAULT NULL, end_lng   DECIMAL(10,7) NULL DEFAULT NULL,
  UNIQUE KEY uq_route_day (user_id, day),
  INDEX (day)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

CREATE TABLE IF NOT EXISTS route_stops (
  id          BIGINT AUTO_INCREMENT PRIMARY KEY,
  day_id      BIGINT NOT NULL,
  customer_id INT NOT NULL,
  seq         INT NOT NULL DEFAULT 0,
  planned     TINYINT(1) NOT NULL DEFAULT 1,
  status      ENUM('planned','checked_in','visited','missed') NOT NULL DEFAULT 'planned',
  UNIQUE KEY uq_route_stop (day_id, customer_id),
  INDEX (customer_id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

CREATE TABLE IF NOT EXISTS visits (
  id            BIGINT AUTO_INCREMENT PRIMARY KEY,
  client_uuid   VARCHAR(40) NOT NULL,
  user_id       INT NOT NULL,
  customer_id   INT NOT NULL,
  day_id        BIGINT NULL DEFAULT NULL,
  stop_id       BIGINT NULL DEFAULT NULL,
  in_at         DATETIME NOT NULL,
  in_lat        DECIMAL(10,7) NULL DEFAULT NULL,
  in_lng        DECIMAL(10,7) NULL DEFAULT NULL,
  in_accuracy_m INT NULL DEFAULT NULL,
  in_distance_m INT NULL DEFAULT NULL,
  selfie_id     BIGINT NULL DEFAULT NULL,                    -- route_files
  out_at        DATETIME NULL DEFAULT NULL,
  out_lat       DECIMAL(10,7) NULL DEFAULT NULL,
  out_lng       DECIMAL(10,7) NULL DEFAULT NULL,
  out_mode      ENUM('manual','auto','day_end') NULL DEFAULT NULL,
  minutes       INT NULL DEFAULT NULL,
  nocollect_reason_id INT NULL DEFAULT NULL,
  nocollect_note VARCHAR(255) NULL DEFAULT NULL,
  promise_date  DATE NULL DEFAULT NULL,
  delay_reason_id INT NULL DEFAULT NULL,
  delay_note    VARCHAR(255) NULL DEFAULT NULL,
  reasons_done  TINYINT(1) NOT NULL DEFAULT 0,
  created_at    DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  UNIQUE KEY uq_visit_uuid (client_uuid),
  INDEX (user_id, in_at), INDEX (customer_id), INDEX (day_id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

CREATE TABLE IF NOT EXISTS route_collections (
  id            BIGINT AUTO_INCREMENT PRIMARY KEY,
  client_uuid   VARCHAR(40) NOT NULL,
  user_id       INT NOT NULL,
  customer_id   INT NOT NULL,
  visit_id      BIGINT NULL DEFAULT NULL,                    -- NULL: entered on the website
  mode          ENUM('cash','upi','bank','cheque') NOT NULL,
  amount        DECIMAL(12,2) NOT NULL,
  ref_no        VARCHAR(60) NULL DEFAULT NULL,               -- UPI / bank reference
  cheque_no     VARCHAR(30) NULL DEFAULT NULL,
  cheque_date   DATE NULL DEFAULT NULL,
  cheque_bank   VARCHAR(80) NULL DEFAULT NULL,
  note          VARCHAR(255) NULL DEFAULT NULL,
  proof_id      BIGINT NULL DEFAULT NULL,                    -- route_files: cash photo / screenshot / cheque photo
  ack_id        BIGINT NULL DEFAULT NULL,                    -- route_files: photo of a handwritten acknowledgement
  status        ENUM('awaiting','needs_correction','verified','rejected','cancelled') NOT NULL DEFAULT 'awaiting',
  reject_reason_id INT NULL DEFAULT NULL,
  reject_note   VARCHAR(255) NULL DEFAULT NULL,
  verified_by   INT NULL DEFAULT NULL,
  verified_at   DATETIME NULL DEFAULT NULL,
  payment_id    BIGINT NULL DEFAULT NULL,                    -- customer_payments, made when verified (phase 3)
  collected_at  DATETIME NOT NULL,
  updated_at    DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  UNIQUE KEY uq_rcol_uuid (client_uuid),
  INDEX (user_id, collected_at), INDEX (customer_id, status), INDEX (visit_id), INDEX (status)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

CREATE TABLE IF NOT EXISTS route_files (
  id          BIGINT AUTO_INCREMENT PRIMARY KEY,
  kind        ENUM('selfie','proof','ack') NOT NULL,
  user_id     INT NULL DEFAULT NULL,
  width       INT NOT NULL DEFAULT 0,
  height      INT NOT NULL DEFAULT 0,
  bytes       INT NOT NULL DEFAULT 0,
  data        MEDIUMBLOB NOT NULL,
  created_at  DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

CREATE TABLE IF NOT EXISTS quotation_files (
  id            BIGINT AUTO_INCREMENT PRIMARY KEY,
  quotation_id  BIGINT NOT NULL,
  kind          ENUM('photo','voice') NOT NULL,
  mime          VARCHAR(40) NOT NULL DEFAULT 'image/jpeg',
  seconds       INT NULL DEFAULT NULL,                       -- voice length
  bytes         INT NOT NULL DEFAULT 0,
  data          MEDIUMBLOB NOT NULL,
  created_by    INT NULL DEFAULT NULL,
  created_at    DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  INDEX (quotation_id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

ALTER TABLE quotations
  ADD COLUMN visit_id    BIGINT NULL DEFAULT NULL,
  ADD COLUMN client_uuid VARCHAR(40) NULL DEFAULT NULL,
  ADD COLUMN seen_at     DATETIME NULL DEFAULT NULL,
  ADD COLUMN seen_by     INT NULL DEFAULT NULL,
  ADD UNIQUE KEY uq_quote_uuid (client_uuid),
  ADD INDEX idx_quote_visit (visit_id);
