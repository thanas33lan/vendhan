-- Edit / delete a saved purchase (supplier bill) — from the mobile app first (includes/purchase.php update_purchase(), delete_purchase()).
-- Stock moves by the difference; refused when the bill has returns, serial numbers or came from a purchase order.
INSERT IGNORE INTO permissions (perm, module, module_label, module_icon, label, description, kind, pages, sort) VALUES
  ('purchases.edit',   'purchases', 'Purchases', 'bi-truck', 'Edit purchase bills', 'Change quantities, rates and payment of a saved purchase; stock follows', 'action', NULL, 603),
  ('purchases.delete', 'purchases', 'Purchases', 'bi-truck', 'Delete purchase bills', 'Removes the bill and takes its stock back out', 'action', NULL, 604);

-- like editing / cancelling bills: off for Staff until the admin switches it on
INSERT IGNORE INTO role_permissions (role_id, perm, allowed)
SELECT r.id, p.perm, 0 FROM roles r JOIN permissions p ON p.perm IN ('purchases.edit', 'purchases.delete') WHERE r.slug = 'staff';
