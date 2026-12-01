-- V036 Proforma invoices and delivery challans: two more kinds of sales document beside quotations (same form, list,
-- print and "convert to bill"). A delivery challan takes the goods out of stock when it is saved; cancelling it brings
-- them back, and converting it to a bill does not take them out a second time.
ALTER TABLE quotations
  ADD COLUMN doc_kind ENUM('quote','proforma','challan') NOT NULL DEFAULT 'quote' AFTER quote_no,
  ADD COLUMN vehicle_no VARCHAR(20) NULL DEFAULT NULL AFTER valid_until,
  ADD INDEX idx_doc_kind (doc_kind);
