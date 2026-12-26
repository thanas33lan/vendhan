-- V075 Service and warranty (includes/service_jobs.php, includes/warranty.php): a phone the shop repairs (shops with "Mobile phones: IMEI
-- numbers" on) or a product under warranty (every other shop), from the customer's request on the website or the counter, to ready /
-- handed over or declined. The customer follows it with the tracking code and gets an email at the start, when it is ready, and when it is
-- declined. service_claims = units sent back to the company / distributor, and what came back.
CREATE TABLE IF NOT EXISTS service_jobs (
  id            INT AUTO_INCREMENT PRIMARY KEY,
  job_no        VARCHAR(30) NOT NULL,                      -- SRV/26-27/0001
  track_code    CHAR(8) NOT NULL,                          -- what the customer types; shown as XXXX-XXXX, printed on the label
  source        ENUM('shop','web') NOT NULL DEFAULT 'shop',
  kind          VARCHAR(10) NOT NULL DEFAULT 'phone',      -- phone (repair) | warranty
  status        VARCHAR(12) NOT NULL DEFAULT 'received',   -- requested, received, repairing, waiting, sent, back, ready, delivered, declined
  customer_id   INT DEFAULT NULL,
  cust_name     VARCHAR(150) NOT NULL,
  cust_phone    VARCHAR(20) DEFAULT NULL,
  cust_email    VARCHAR(150) DEFAULT NULL,
  brand         VARCHAR(60) DEFAULT NULL,
  model         VARCHAR(180) DEFAULT NULL,
  imei          VARCHAR(80) DEFAULT NULL,                  -- IMEI / serial number
  item_id       INT DEFAULT NULL,                          -- warranty: the product, its bill and how long the warranty runs
  invoice_id    INT DEFAULT NULL,
  bill_no       VARCHAR(40) DEFAULT NULL,
  sold_on       DATE DEFAULT NULL,
  warranty_until DATE DEFAULT NULL,
  service_need  VARCHAR(200) NOT NULL,                     -- screen, battery …
  comments      VARCHAR(2000) DEFAULT NULL,                -- the customer's own words
  accessories   VARCHAR(200) DEFAULT NULL,                 -- left with the phone: charger, SIM …
  estimate      DECIMAL(12,2) DEFAULT NULL,                -- the customer sees it
  promised_on   DATE DEFAULT NULL,                         -- … and this
  reason        VARCHAR(30) DEFAULT NULL,                  -- why it was declined: SERVICE_REASONS
  reason_note   VARCHAR(500) DEFAULT NULL,                 -- … in the shop's own words; the customer sees both
  staff_note    VARCHAR(1000) DEFAULT NULL,                -- only the shop sees it
  received_at   DATETIME DEFAULT NULL,                     -- the phone is (was) in the shop
  mailed_received DATETIME DEFAULT NULL,                   -- each email goes by itself once
  mailed_ready    DATETIME DEFAULT NULL,
  mailed_declined DATETIME DEFAULT NULL,
  client_uuid   VARCHAR(40) DEFAULT NULL,                  -- the app / form sends a job again after a lost answer: never twice
  ip_hash       CHAR(40) DEFAULT NULL,                     -- website requests: how many from one address
  created_by    INT DEFAULT NULL,
  created_at    DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  updated_at    DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  UNIQUE KEY uq_service_job_no (job_no),
  UNIQUE KEY uq_service_track (track_code),
  UNIQUE KEY uq_service_uuid (client_uuid),
  INDEX (status), INDEX (customer_id), INDEX (cust_phone), INDEX (imei), INDEX (ip_hash, created_at)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

-- every change of the status, for the customer's timeline
CREATE TABLE IF NOT EXISTS service_job_events (
  id          INT AUTO_INCREMENT PRIMARY KEY,
  job_id      INT NOT NULL,
  status      VARCHAR(12) NOT NULL,
  note        VARCHAR(500) DEFAULT NULL,                   -- the customer sees it
  created_by  INT DEFAULT NULL,
  created_at  DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  INDEX (job_id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

-- one unit sent back to the company / distributor: which number, when, and what came back when (back_on NULL = still there)
CREATE TABLE IF NOT EXISTS service_claims (
  id            INT AUTO_INCREMENT PRIMARY KEY,
  claim_no      VARCHAR(30) NOT NULL,                      -- CLM/26-27/0001
  job_id        INT DEFAULT NULL,                          -- the customer's service / warranty job; NULL = the shop's own unit
  item_id       INT DEFAULT NULL,
  product       VARCHAR(180) NOT NULL,
  serial_out    VARCHAR(80) DEFAULT NULL,                  -- the number given to the company
  prev_status   VARCHAR(12) DEFAULT NULL,                  -- … and what it was on the register (item_serials): sold | in_stock
  invoice_id    INT DEFAULT NULL,                          -- the bill it was sold on
  supplier_id   INT DEFAULT NULL,
  company       VARCHAR(150) NOT NULL,
  ref_no        VARCHAR(80) DEFAULT NULL,                  -- the company's complaint / docket number
  courier       VARCHAR(150) DEFAULT NULL,
  sent_on       DATE NOT NULL,
  note_out      VARCHAR(500) DEFAULT NULL,
  outcome       VARCHAR(12) DEFAULT NULL,                  -- replaced, repaired, credit, rejected
  serial_in     VARCHAR(80) DEFAULT NULL,                  -- the number of the new unit
  amount        DECIMAL(12,2) DEFAULT NULL,                -- credit given / charge paid
  back_on       DATE DEFAULT NULL,
  note_back     VARCHAR(500) DEFAULT NULL,
  client_uuid   VARCHAR(40) DEFAULT NULL,
  created_by    INT DEFAULT NULL,
  closed_by     INT DEFAULT NULL,
  created_at    DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  updated_at    DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  UNIQUE KEY uq_service_claim_no (claim_no),
  UNIQUE KEY uq_service_claim_uuid (client_uuid),
  INDEX (job_id), INDEX (item_id, serial_out), INDEX (serial_in), INDEX (supplier_id), INDEX (back_on)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

-- photos (resized JPEG, in data) and one video (a private file, its name in disk_name) of the phone; only the shop sees them
CREATE TABLE IF NOT EXISTS service_job_files (
  id          INT AUTO_INCREMENT PRIMARY KEY,
  job_id      INT NOT NULL,
  kind        ENUM('photo','video') NOT NULL DEFAULT 'photo',
  title       VARCHAR(150) DEFAULT NULL,
  mime        VARCHAR(40) NOT NULL,
  bytes       INT NOT NULL DEFAULT 0,
  data        MEDIUMBLOB DEFAULT NULL,
  disk_name   VARCHAR(80) DEFAULT NULL,
  created_by  INT DEFAULT NULL,
  created_at  DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  INDEX (job_id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

INSERT INTO permissions (perm, module, module_label, module_icon, label, description, kind, pages, sort) VALUES
  ('service.view', 'service', 'Service and warranty', 'bi-tools', 'See service and warranty jobs', 'The list of jobs, one job and its label, the units sent to the company', 'page', 'admin/service/index.php,admin/service/view.php,admin/service/file.php,admin/service/claims.php', 1400),
  ('service.manage', 'service', 'Service and warranty', 'bi-tools', 'Add and update service and warranty jobs', 'Take in a phone or product, change its status, decline, email the customer, send units to the company and take them back', 'action', 'admin/service/edit.php', 1401)
ON DUPLICATE KEY UPDATE module = VALUES(module), module_label = VALUES(module_label), module_icon = VALUES(module_icon), label = VALUES(label),
  description = VALUES(description), kind = VALUES(kind), pages = VALUES(pages), sort = VALUES(sort);

-- how long a product's warranty runs from the bill date; the last day of a sold unit; and the claim a replacement unit came from
ALTER TABLE items ADD COLUMN warranty_months SMALLINT UNSIGNED NULL DEFAULT NULL;
ALTER TABLE item_serials ADD COLUMN warranty_until DATE NULL DEFAULT NULL, ADD COLUMN claim_id INT NULL DEFAULT NULL;
