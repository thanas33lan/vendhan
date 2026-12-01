-- V037 Cash & bank books, cheques, day book and profit & loss.
--   bank_accounts    the shop's bank accounts; `modes` = payment modes that land in it (e.g. "UPI,Card"). Cash in hand
--                    is not a row: its opening balance is in settings (cash_opening_balance / cash_opening_date).
--   money_transfers  money moved without a bill: cash deposited in the bank, withdrawn, owner's money in, bank
--                    charges … from_acc / to_acc: 0 = cash in hand, n = bank_accounts.id, NULL = outside the business.
--   cheques          status of payments made by cheque (pending → cleared / bounced). A cheque counts in the bank
--                    book on the day it clears; a bounced cheque is reversed on the party's account.
CREATE TABLE IF NOT EXISTS bank_accounts (
  id              INT AUTO_INCREMENT PRIMARY KEY,
  name            VARCHAR(100) NOT NULL,
  account_no      VARCHAR(40) NULL DEFAULT NULL,
  ifsc            VARCHAR(20) NULL DEFAULT NULL,
  modes           VARCHAR(120) NULL DEFAULT NULL,
  opening_balance DECIMAL(12,2) NOT NULL DEFAULT 0,
  opening_date    DATE NULL DEFAULT NULL,
  is_default      TINYINT(1) NOT NULL DEFAULT 0,
  active          TINYINT(1) NOT NULL DEFAULT 1,
  created_at      DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

CREATE TABLE IF NOT EXISTS money_transfers (
  id          INT AUTO_INCREMENT PRIMARY KEY,
  entry_date  DATE NOT NULL,
  from_acc    INT NULL DEFAULT NULL,
  to_acc      INT NULL DEFAULT NULL,
  amount      DECIMAL(12,2) NOT NULL,
  note        VARCHAR(255) NULL DEFAULT NULL,
  created_by  INT NULL DEFAULT NULL,
  created_at  DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  INDEX (entry_date)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

CREATE TABLE IF NOT EXISTS cheques (
  id              INT AUTO_INCREMENT PRIMARY KEY,
  source          ENUM('invoice','customer_payment','supplier_payment') NOT NULL,
  source_id       BIGINT NOT NULL,
  cheque_no       VARCHAR(30) NULL DEFAULT NULL,
  cheque_date     DATE NULL DEFAULT NULL,
  bank_name       VARCHAR(80) NULL DEFAULT NULL,
  status          ENUM('pending','cleared','bounced') NOT NULL DEFAULT 'pending',
  status_date     DATE NULL DEFAULT NULL,
  bank_account_id INT NULL DEFAULT NULL,
  reversal_id     BIGINT NULL DEFAULT NULL,
  note            VARCHAR(255) NULL DEFAULT NULL,
  updated_by      INT NULL DEFAULT NULL,
  updated_at      DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  UNIQUE KEY uq_cheque_source (source, source_id), INDEX (status)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

INSERT INTO permissions (perm, module, module_label, module_icon, label, description, kind, pages, sort) VALUES
  ('books.view',     'books',   'Cash & Bank', 'bi-bank2', 'Cash & bank books, cheques', 'Cash in hand, bank balances, running books, cheque register', 'page', 'admin/books/index.php', 950),
  ('books.manage',   'books',   'Cash & Bank', 'bi-bank2', 'Bank accounts, money entries & cheque status', 'Add bank accounts, deposit / withdraw, clear or bounce cheques', 'action', NULL, 951),
  ('reports.daybook','reports', 'Reports',     'bi-bar-chart', 'Day book', 'Every bill, payment, purchase and expense of a day', 'page', 'admin/reports/daybook.php', 1108),
  ('reports.pnl',    'reports', 'Reports',     'bi-bar-chart', 'Profit & loss statement', 'Sales, cost of goods, expenses and net profit', 'page', 'admin/reports/pnl.php', 1109)
ON DUPLICATE KEY UPDATE module = VALUES(module), module_label = VALUES(module_label), module_icon = VALUES(module_icon), label = VALUES(label),
  description = VALUES(description), kind = VALUES(kind), pages = VALUES(pages), sort = VALUES(sort);
UPDATE permissions SET pages = 'admin/reports/gst_month.php,admin/reports/gst_export.php,admin/reports/gstr.php', label = 'GST Monthly, GST returns & export' WHERE perm = 'reports.gst';
-- Staff: like the other money reports, off until the admin switches them on
INSERT IGNORE INTO role_permissions (role_id, perm, allowed)
SELECT r.id, p.perm, 0 FROM roles r JOIN permissions p WHERE r.slug = 'staff' AND p.perm IN ('books.view', 'books.manage', 'reports.pnl');
