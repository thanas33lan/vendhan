-- Customers billed under the DIRECT CUSTOMERS day bill: their GST bills become receipts (26A, 26B …) of the day bill,
-- but stay in the customer's own name, so their dues and payments are tracked on their own ledger.
ALTER TABLE customers ADD COLUMN day_bill TINYINT(1) NOT NULL DEFAULT 0 AFTER customer_type;
