-- V072 (app 1.75) Every payment can say which bank account the money came from or went to. NULL = decided by the payment mode and the
-- default accounts (as before). Used only with UPI, card and bank modes: cash is always cash in hand, a cheque's account is in `cheques`.
-- When a default changes, older entries first get the account they are in now (includes/money_accounts.php money_accounts_freeze()).
ALTER TABLE customer_payments ADD COLUMN account_id INT NULL DEFAULT NULL;
ALTER TABLE supplier_payments ADD COLUMN account_id INT NULL DEFAULT NULL;
ALTER TABLE credit_notes      ADD COLUMN account_id INT NULL DEFAULT NULL;
ALTER TABLE invoices          ADD COLUMN account_id INT NULL DEFAULT NULL;
ALTER TABLE expenses          ADD COLUMN account_id INT NULL DEFAULT NULL;
