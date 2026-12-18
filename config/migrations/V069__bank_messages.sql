-- V069 (app 1.67) Bank messages answered in the app: which customer, supplier, loan or expense a bank SMS was (money in, money
-- out, a cheque that came to the bank), or that it was not the shop's. One row per message, so it is never saved twice, and the next
-- message with the same name picks the same party by itself. The SMS itself stays on the phone. includes/bank_messages.php.
CREATE TABLE IF NOT EXISTS bank_messages (
  id          INT AUTO_INCREMENT PRIMARY KEY,
  ukey        CHAR(40) NOT NULL,                        -- the bank's reference (or amount + name + time) as a hash
  kind        ENUM('in','out','cheque') NOT NULL,
  amount      DECIMAL(14,2) NOT NULL,
  who         VARCHAR(80) DEFAULT NULL,                 -- the name as the bank wrote it
  who_key     VARCHAR(80) DEFAULT NULL,                 -- … letters and digits only, for the next message
  ref_no      VARCHAR(40) DEFAULT NULL,
  account     VARCHAR(8) DEFAULT NULL,                  -- last digits of the shop's account
  msg_at      DATETIME NOT NULL,
  status      ENUM('saved','ignored') NOT NULL DEFAULT 'saved',
  party_type  ENUM('customer','supplier','loan','expense') DEFAULT NULL,
  party_id    INT DEFAULT NULL,                         -- the customer, supplier or loan
  category    VARCHAR(80) DEFAULT NULL,                 -- the expense's category
  source      VARCHAR(20) DEFAULT NULL,                 -- where the money was entered: customer_payments, supplier_payments,
  source_id   BIGINT DEFAULT NULL,                      -- money_transfers (loans) or expenses, and its id
  created_by  INT DEFAULT NULL,
  created_at  DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  UNIQUE KEY uq_bank_message (ukey),
  INDEX (who_key, kind),
  INDEX (source, source_id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;
