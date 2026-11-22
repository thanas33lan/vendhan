-- V021 Late bills: a GST bill entered after its month's GST return was filed.
-- It keeps its real date and gets its own number after that date's last bill (VEN2026-27/12 -> VEN2026-27/12LT001),
-- and is reported in the GST return of the month it was entered (gst_period), not in its own (already filed) month.
-- NULL = an ordinary bill, reported in the month of its own date.
ALTER TABLE invoices ADD COLUMN gst_period CHAR(7) NULL DEFAULT NULL AFTER invoice_date, ADD INDEX idx_gst_period (gst_period);
