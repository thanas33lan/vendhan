-- V070 (app 1.67) A customer's payment reminder that asks for everything they owe follows their balance: a new bill or a payment
-- changes the amount it shows. 1 = the whole balance, 0 = a fixed amount (an instalment), NULL = made before this update
-- (worked out from what the customer owed when it was made). includes/task_reminders.php task_reminder_due().
ALTER TABLE task_reminders ADD COLUMN whole_due TINYINT(1) NULL DEFAULT NULL;
