-- Entries kept only on a customer's account (e.g. an imported credit book): shown on the ledger / statement / reminders,
-- left out of sales, collections, GST and stock reports.
ALTER TABLE invoices ADD COLUMN account_only TINYINT(1) NOT NULL DEFAULT 0 AFTER invoice_type;
ALTER TABLE customer_payments ADD COLUMN account_only TINYINT(1) NOT NULL DEFAULT 0 AFTER note;
