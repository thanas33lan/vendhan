-- V025 One party, one account: a supplier can also be a customer (we buy from them and sell / give goods to them).
-- suppliers.customer_id links the supplier to its customer record; admin/party/account.php shows both as one
-- account with one net balance. Each side keeps its own bills / purchases, so GST and stock reports are unchanged.
ALTER TABLE suppliers ADD COLUMN customer_id INT NULL DEFAULT NULL AFTER opening_balance, ADD UNIQUE KEY uq_supplier_customer (customer_id);
