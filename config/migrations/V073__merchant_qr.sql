-- V073 (app 1.76) Merchant QR (G-Pay / PhonePe / Paytm business): an account that keeps the money customers pay on the shop's QR until the
-- QR company deposits it in the bank account it is linked to. settles_to = that bank account (bank_accounts.id); NULL = an ordinary bank account.
-- includes/money_accounts.php (merchant QR part).
ALTER TABLE bank_accounts ADD COLUMN settles_to INT NULL DEFAULT NULL;
