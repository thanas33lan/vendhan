-- Saved bill PDFs carry a UPI QR for the amount due; rebuild them when the bill or its payments change.
ALTER TABLE invoices ADD COLUMN updated_at DATETIME NULL DEFAULT NULL ON UPDATE CURRENT_TIMESTAMP AFTER created_at;
