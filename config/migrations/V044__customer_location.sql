-- V044 Where a customer's shop is: latitude / longitude (picked on the phone from the current position, or typed).
-- The customer's shop photo needs no change: it is a party_files row with kind = 'shop' (V026), one per customer.
-- The code works before this runs: it only reads / writes these columns once they exist (customer_geo_ready()).
ALTER TABLE customers
  ADD COLUMN latitude  DECIMAL(10,7) NULL DEFAULT NULL,
  ADD COLUMN longitude DECIMAL(10,7) NULL DEFAULT NULL;
