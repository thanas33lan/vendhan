-- V056 A photo for each login (Settings → Users): a small copy (about 256 px, WebP/PNG). The app shows it on its lock
-- screen ("Welcome, <name>") and a review written by that login carries it to the websites (before the shop's logo).
ALTER TABLE users ADD COLUMN photo MEDIUMBLOB DEFAULT NULL;
ALTER TABLE app_reviews ADD COLUMN user_photo MEDIUMBLOB DEFAULT NULL;
