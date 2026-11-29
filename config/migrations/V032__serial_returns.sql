-- V032 Serial numbers on purchase returns: a unit sent back to the supplier leaves stock as "returned"
-- (item_serials.return_id = the return), and the return's lines keep the serials (printed on the debit note).
ALTER TABLE item_serials
  MODIFY status ENUM('in_stock','sold','returned') NOT NULL DEFAULT 'in_stock',
  ADD COLUMN return_id INT DEFAULT NULL AFTER invoice_id,
  ADD INDEX (return_id);
ALTER TABLE purchase_return_items ADD COLUMN serials TEXT DEFAULT NULL;
