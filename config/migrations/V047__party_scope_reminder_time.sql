-- V047 (1) A login can be limited to its own customers and suppliers (includes/party_scope.php): users.party_scope = 1
-- means the login sees only the customers / suppliers mapped to it in user_parties (their bills, purchases, payments,
-- ledgers); nothing mapped = an empty list. Customers / suppliers such a login adds are mapped to it at once.
-- (2) Due reminders get a time of day: the app rings at that time (task_reminders.due_time; NULL = no time).
ALTER TABLE users ADD COLUMN party_scope TINYINT(1) NOT NULL DEFAULT 0 AFTER role;
CREATE TABLE IF NOT EXISTS user_parties (
  user_id    INT NOT NULL,
  party_type ENUM('customer','supplier') NOT NULL,
  party_id   INT NOT NULL,
  created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (user_id, party_type, party_id),
  INDEX (party_type, party_id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;
ALTER TABLE task_reminders ADD COLUMN due_time TIME NULL DEFAULT NULL AFTER due_date;
