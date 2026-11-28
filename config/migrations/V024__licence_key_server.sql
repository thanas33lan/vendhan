-- V024 Each licence key carries the licence server's address (encoded inside the key), so a customer copy knows
-- where to activate it without any LICENCE_SERVER_URL setting. This is the address the key was made with.
ALTER TABLE licence_keys ADD COLUMN server_addr VARCHAR(190) DEFAULT NULL AFTER edition;
