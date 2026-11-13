-- Retail / dealer customers with a separate dealer price per item.
-- Dealer customers are billed at items.dealer_price (falls back to sale_price when it is 0).
ALTER TABLE customers ADD COLUMN customer_type ENUM('retail','dealer') NOT NULL DEFAULT 'retail' AFTER name;
ALTER TABLE items ADD COLUMN dealer_price DECIMAL(12,2) NOT NULL DEFAULT 0 AFTER sale_price;

-- Backfill from the old APSTECH software (only where old data was imported): its dealer rate is tblstockitem.dlrrate.
UPDATE items i
  JOIN legacy_map m ON m.entity = 'item' AND m.new_id = i.id
  JOIN old_tblstockitem s ON s.stockitemid = m.old_id
   SET i.dealer_price = ROUND(s.dlrrate, 2)
 WHERE s.dlrrate > 0 AND i.dealer_price = 0;
