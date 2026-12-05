-- V052 The online shop (V050) is taken out for now: its pages and menu are gone, so its permissions and switch go too.
-- The tables item_images, web_orders and web_order_items stay (no data is lost); they are unused until the shop comes back.
DELETE FROM role_permissions WHERE perm IN ('shop.orders', 'shop.photos');
DELETE FROM permissions WHERE perm IN ('shop.orders', 'shop.photos');
DELETE FROM settings WHERE k = 'shop_on';
