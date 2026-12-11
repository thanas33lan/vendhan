-- V065 Legal name (as per GST registration) for suppliers; `name` is the trade / shop name — same as customers (V007).
ALTER TABLE suppliers ADD COLUMN legal_name VARCHAR(200) NULL DEFAULT NULL AFTER name;
