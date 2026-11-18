-- Supplier of a product (chosen on the product form; a new supplier can be added there too). NULL = not set.
ALTER TABLE items ADD COLUMN supplier_id INT NULL DEFAULT NULL AFTER category, ADD INDEX (supplier_id);
