-- Note about the actual buyer on a DIRECT CUSTOMERS bill (name / phone / vehicle), printed under the customer name.
ALTER TABLE invoices ADD COLUMN customer_note VARCHAR(200) NULL DEFAULT NULL AFTER customer_phone;
