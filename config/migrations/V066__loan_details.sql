-- V066 (app 1.48) Loans in detail: without interest, paid back in daily / weekly / monthly instalments, also for a supplier's bills.
--   kind         money    = money borrowed: booked in when taken, every instalment is booked out
--                supplier = a supplier's bills paid in instalments: no money comes in, every instalment is a payment to that
--                           supplier (supplier_payments.loan_id), so what we owe the supplier goes down with it
--   repay_total  what has to be given back in all (no interest: the amount itself). NULL = older loans: EMI × number of EMIs
--   settled      closed by hand before everything was paid
ALTER TABLE loans
  ADD COLUMN kind ENUM('money','supplier') NOT NULL DEFAULT 'money' AFTER id,
  ADD COLUMN supplier_id INT NULL DEFAULT NULL AFTER kind,
  ADD COLUMN repay_total DECIMAL(12,2) NULL DEFAULT NULL AFTER interest_rate,
  ADD COLUMN phone VARCHAR(20) NULL DEFAULT NULL AFTER lender,
  ADD COLUMN ref_no VARCHAR(60) NULL DEFAULT NULL AFTER phone,
  ADD COLUMN settled TINYINT(1) NOT NULL DEFAULT 0 AFTER active;
ALTER TABLE supplier_payments ADD COLUMN loan_id INT NULL DEFAULT NULL;
