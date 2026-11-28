-- V027 Group quotations: one wholesale price list sent to one or more customers, each with their own quantities
-- (e.g. "Sep 26 Order" for TS and Anbu). Printed in our own format: company name and order month, no address / GST
-- details; as a PDF with GST or without GST (admin/quotations/group*.php, includes/group_quote.php).
CREATE TABLE IF NOT EXISTS group_quotes (
  id          INT AUTO_INCREMENT PRIMARY KEY,
  quote_no    VARCHAR(30) NOT NULL UNIQUE,              -- GQ/<FY>/0001
  title       VARCHAR(120) NOT NULL,                    -- e.g. Sep 26 Order
  order_month DATE NOT NULL,                            -- first day of the order month
  notes       VARCHAR(400) DEFAULT NULL,
  created_by  INT DEFAULT NULL,
  created_at  DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  updated_at  DATETIME DEFAULT NULL,
  INDEX (order_month)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

-- the customers (columns) of a group quotation
CREATE TABLE IF NOT EXISTS group_quote_parties (
  id          INT AUTO_INCREMENT PRIMARY KEY,
  gq_id       INT NOT NULL,
  customer_id INT DEFAULT NULL,                         -- empty = a name typed only
  name        VARCHAR(60) NOT NULL,                     -- short column name: TS, Anbu …
  sort        INT NOT NULL DEFAULT 0,
  INDEX (gq_id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

-- the products (rows): one price for everybody
CREATE TABLE IF NOT EXISTS group_quote_lines (
  id          INT AUTO_INCREMENT PRIMARY KEY,
  gq_id       INT NOT NULL,
  item_id     INT DEFAULT NULL,
  product     VARCHAR(150) NOT NULL,                    -- 4T SM
  pack_size   VARCHAR(30) DEFAULT NULL,                 -- nett quantity: 350ml, 1L
  unit        VARCHAR(20) NOT NULL DEFAULT 'Box',       -- what the quantity is counted in: Box, Case, Pack, Nos …
  per_unit    DECIMAL(10,3) NOT NULL DEFAULT 1,         -- packs in one unit (40 bottles in a box)
  rate        DECIMAL(12,4) NOT NULL DEFAULT 0,         -- price per pack BEFORE GST
  gst_rate    DECIMAL(5,2) NOT NULL DEFAULT 18,
  sort        INT NOT NULL DEFAULT 0,
  INDEX (gq_id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

-- how many units each customer takes of each product
CREATE TABLE IF NOT EXISTS group_quote_qty (
  line_id     INT NOT NULL,
  party_id    INT NOT NULL,
  qty         DECIMAL(10,3) NOT NULL DEFAULT 0,
  PRIMARY KEY (line_id, party_id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;
