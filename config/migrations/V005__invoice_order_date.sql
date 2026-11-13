-- Optional customer order date captured on the bill (printed only when filled in).
ALTER TABLE invoices ADD COLUMN order_date DATE NULL DEFAULT NULL AFTER invoice_date;
