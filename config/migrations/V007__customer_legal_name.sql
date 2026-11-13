-- Legal name (as per GST registration) for customers; `name` is the trade / shop name. Required for dealers.
ALTER TABLE customers ADD COLUMN legal_name VARCHAR(200) NULL DEFAULT NULL AFTER name;
