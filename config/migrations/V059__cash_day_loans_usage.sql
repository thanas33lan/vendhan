-- V059 (app 1.35) Day open / close of cash in hand, loans with EMI reminders, time each login spends in the app / website.
--   cash_days   one row per day: the opening cash counted in the morning (must match the last closing — a difference is
--               explained and booked), and the closing cash counted at night against what the books expect.
--   loans       money borrowed (bank, finance, a person): principal, interest, EMI and how often (day / week / month);
--               taking it books the money in, every EMI paid books it out; a repeating reminder tells when the EMI is due.
--   app_usage   seconds a login spent per day (app polls every 30 s, website pages) — My profile shows it.
CREATE TABLE IF NOT EXISTS cash_days (
  day               DATE PRIMARY KEY,
  opening           DECIMAL(12,2) NULL DEFAULT NULL,       -- counted in the morning
  opening_expected  DECIMAL(12,2) NULL DEFAULT NULL,       -- what the books said (the last closing)
  opened_by         INT NULL DEFAULT NULL,
  opened_at         DATETIME NULL DEFAULT NULL,
  closing           DECIMAL(12,2) NULL DEFAULT NULL,       -- counted at night
  closing_expected  DECIMAL(12,2) NULL DEFAULT NULL,
  closed_by         INT NULL DEFAULT NULL,
  closed_at         DATETIME NULL DEFAULT NULL,
  note              VARCHAR(255) NULL DEFAULT NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

CREATE TABLE IF NOT EXISTS loans (
  id             INT AUTO_INCREMENT PRIMARY KEY,
  lender         VARCHAR(120) NOT NULL,
  principal      DECIMAL(12,2) NOT NULL,
  interest_rate  DECIMAL(6,2) NOT NULL DEFAULT 0,          -- % per year
  emi_amount     DECIMAL(12,2) NOT NULL DEFAULT 0,
  emi_every      ENUM('day','week','month') NOT NULL DEFAULT 'month',
  emis           INT NOT NULL DEFAULT 0,                   -- how many EMIs in all (0 = not fixed)
  first_emi      DATE NOT NULL,
  taken_on       DATE NOT NULL,
  into_acc       INT NOT NULL DEFAULT 0,                   -- 0 = cash in hand, n = bank_accounts.id
  reminder_id    INT NULL DEFAULT NULL,
  note           VARCHAR(255) NULL DEFAULT NULL,
  active         TINYINT(1) NOT NULL DEFAULT 1,
  created_by     INT NULL DEFAULT NULL,
  created_at     DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

-- money entries made by a day close / a loan point back to it (the book shows "Loan from …", "EMI …", "Cash short: …")
ALTER TABLE money_transfers
  ADD COLUMN loan_id INT NULL DEFAULT NULL,
  ADD COLUMN cash_day DATE NULL DEFAULT NULL;

CREATE TABLE IF NOT EXISTS app_usage (
  user_id  INT NOT NULL,
  day      DATE NOT NULL,
  seconds  INT NOT NULL DEFAULT 0,
  last_at  DATETIME NOT NULL,
  PRIMARY KEY (user_id, day)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

-- reminders may repeat every day (daily EMI)
ALTER TABLE task_reminders MODIFY repeat_every ENUM('none','day','week','month') NOT NULL DEFAULT 'none';
