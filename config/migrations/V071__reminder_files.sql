-- V071 (app 1.68) Photos and PDFs with a reminder: the cheque, front and back, the supplier's bill … Photos are kept as resized JPEG,
-- a PDF as it came (its data starts with %PDF-); private (served by admin/reminders/file.php and the app's API), part of the daily
-- backup. includes/reminder_files.php.
CREATE TABLE IF NOT EXISTS reminder_files (
  id           INT AUTO_INCREMENT PRIMARY KEY,
  reminder_id  INT NOT NULL,
  title        VARCHAR(150) DEFAULT NULL,                -- original file name
  width        INT DEFAULT NULL,
  height       INT DEFAULT NULL,
  bytes        INT NOT NULL DEFAULT 0,
  data         MEDIUMBLOB NOT NULL,
  created_by   INT DEFAULT NULL,
  created_at   DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  INDEX (reminder_id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;
