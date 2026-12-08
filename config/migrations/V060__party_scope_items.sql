-- V060 (app 1.39) A limited login can also be limited to its own products (includes/party_scope.php):
--   users.item_scope = 1  → the login sees only the products mapped to it in user_parties (party_type 'item'), and the
--                           products it adds itself. Nothing mapped = no products. 0 (every login until now) = all products.
-- Set when the login is made or changed (website Settings → Users, the app's Users page).
ALTER TABLE user_parties MODIFY party_type ENUM('customer','supplier','item') NOT NULL;
ALTER TABLE users ADD COLUMN item_scope TINYINT(1) NOT NULL DEFAULT 0 AFTER party_scope;
