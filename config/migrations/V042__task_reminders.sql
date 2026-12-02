-- V042 Own reminders ("Cheques & to-dos" tab on the Reminders page): a post-dated cheque given to / received from a
-- party, a payment to make, or any task — once or repeating every week / month. Shown in the header "Today" strip
-- from remind_before days before the date (includes/task_reminders.php). Done on a repeating one moves it to the next date.
CREATE TABLE IF NOT EXISTS task_reminders (
  id            INT AUTO_INCREMENT PRIMARY KEY,
  kind          ENUM('cheque','payment','task') NOT NULL DEFAULT 'task',
  title         VARCHAR(150) NOT NULL,
  supplier_id   INT NULL DEFAULT NULL,
  customer_id   INT NULL DEFAULT NULL,
  amount        DECIMAL(12,2) NULL DEFAULT NULL,
  cheque_no     VARCHAR(30) NULL DEFAULT NULL,
  bank_name     VARCHAR(80) NULL DEFAULT NULL,
  due_date      DATE NOT NULL,
  remind_before TINYINT UNSIGNED NOT NULL DEFAULT 1,      -- days before due_date it starts showing
  repeat_every  ENUM('none','week','month') NOT NULL DEFAULT 'none',
  note          VARCHAR(255) NULL DEFAULT NULL,
  status        ENUM('open','done','cancelled') NOT NULL DEFAULT 'open',
  last_done_on  DATE NULL DEFAULT NULL,
  created_by    INT NULL DEFAULT NULL,
  created_at    DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  updated_at    DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  INDEX (status, due_date)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;
