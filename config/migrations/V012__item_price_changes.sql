-- Every change to a product's buying / selling price, with where it came from (supplier purchase, a bill's
-- "save as new price", or the item form). Changes from a supplier purchase start unseen (seen_at NULL) and
-- show as a notification on the Stock list and the product page until marked as seen.
CREATE TABLE IF NOT EXISTS item_price_changes (
  id          BIGINT AUTO_INCREMENT PRIMARY KEY,
  item_id     INT NOT NULL,
  field       VARCHAR(20) NOT NULL,            -- purchase_price | sale_price | dealer_price | mrp
  old_value   DECIMAL(12,4) NOT NULL DEFAULT 0, -- before GST (mrp: incl. GST), same as items
  new_value   DECIMAL(12,4) NOT NULL DEFAULT 0,
  source      VARCHAR(20) NOT NULL,            -- purchase | bill | manual
  ref_id      INT DEFAULT NULL,                -- purchases.id / invoices.id
  supplier_id INT DEFAULT NULL,
  created_by  INT DEFAULT NULL,
  created_at  DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  seen_at     DATETIME DEFAULT NULL,
  INDEX (item_id, id), INDEX (seen_at)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;
