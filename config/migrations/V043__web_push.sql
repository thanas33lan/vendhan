-- V043 Morning notification in the browser (web push, includes/web_push.php): one row per browser that turned it on
-- (Reminders → Cheques & To-dos → Morning notification). tools/morning_brief.php (cron, every 15 min) sends an empty
-- push at the shop's time; the browser then asks admin/api/push.php?a=brief for that user's brief and shows it.
CREATE TABLE IF NOT EXISTS push_subscriptions (
  id            INT AUTO_INCREMENT PRIMARY KEY,
  user_id       INT NOT NULL,
  endpoint      TEXT NOT NULL,
  endpoint_hash CHAR(64) NOT NULL UNIQUE,
  p256dh        VARCHAR(200) NULL DEFAULT NULL,
  auth          VARCHAR(100) NULL DEFAULT NULL,
  device        VARCHAR(150) NULL DEFAULT NULL,
  created_at    DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  last_sent_at  DATETIME NULL DEFAULT NULL,
  fails         INT NOT NULL DEFAULT 0,
  INDEX (user_id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;
