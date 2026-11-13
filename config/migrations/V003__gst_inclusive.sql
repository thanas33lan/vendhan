-- Prices including / excluding GST.
-- items.price_includes_gst: how this product's prices are entered and shown (stored prices are always before GST).
-- invoices.prices_include_gst: the bill's rates were entered including GST (stored line rates are before GST).
ALTER TABLE items
  ADD COLUMN price_includes_gst TINYINT(1) NOT NULL DEFAULT 0 AFTER mrp,
  MODIFY purchase_price DECIMAL(12,4) NOT NULL DEFAULT 0,
  MODIFY sale_price     DECIMAL(12,4) NOT NULL DEFAULT 0,
  MODIFY dealer_price   DECIMAL(12,4) NOT NULL DEFAULT 0;
ALTER TABLE invoices ADD COLUMN prices_include_gst TINYINT(1) NOT NULL DEFAULT 0 AFTER is_interstate;

-- Restore full precision from the old software where the stored price is that value rounded to paise
-- (e.g. 237.29 -> 237.2880, so 18% GST gives exactly 280.00).
UPDATE items i
  JOIN legacy_map m ON m.entity = 'item' AND m.new_id = i.id
  JOIN old_tblstockitem s ON s.stockitemid = m.old_id
   SET i.sale_price     = IF(ROUND(s.selling_price, 2) = ROUND(i.sale_price, 2), ROUND(s.selling_price, 4), i.sale_price),
       i.dealer_price   = IF(ROUND(s.dlrrate, 2)       = ROUND(i.dealer_price, 2), ROUND(s.dlrrate, 4), i.dealer_price),
       i.purchase_price = IF(ROUND(s.purchase_rate, 2) = ROUND(i.purchase_price, 2), ROUND(s.purchase_rate, 4), i.purchase_price);
