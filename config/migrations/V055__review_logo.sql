-- V055 App reviews carry the shop's logo: a small copy (about 200 px, WebP/PNG) made on the shop's own site when the
-- review is sent, kept on the licence server and served by testimonials.php?logo=<id> — fast for the websites, and the
-- shop's own server does not have to be up. NULL = no logo (reviews from the licence server's own shop use its current logo).
ALTER TABLE app_reviews ADD COLUMN shop_logo MEDIUMBLOB DEFAULT NULL;
