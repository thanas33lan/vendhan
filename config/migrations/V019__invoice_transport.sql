-- Transport details printed on the Tally-style GST invoice (Settings → Company → Bill design).
ALTER TABLE invoices
  ADD COLUMN vehicle_no VARCHAR(20) NULL DEFAULT NULL AFTER order_date,
  ADD COLUMN lr_no VARCHAR(40) NULL DEFAULT NULL AFTER vehicle_no;
-- rates typed including GST keep 4 decimals before GST, so the bill can print the typed rate back exactly (250.00, not 250.01)
ALTER TABLE invoice_items MODIFY rate DECIMAL(12,4) NOT NULL DEFAULT 0;
