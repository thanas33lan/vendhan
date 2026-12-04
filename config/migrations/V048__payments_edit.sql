-- V048 Change a saved payment from the app (includes/payment_edit.php): amount, mode, date, note, the bill it is against.
-- Like deleting payments: off for Staff until the admin switches it on.
INSERT IGNORE INTO permissions (perm, module, module_label, module_icon, label, description, kind, pages, sort) VALUES
  ('payments.edit', 'customers', 'Customers', 'bi-people', 'Change received / paid amounts', 'Amount, mode, date, note and bill of a saved payment (customers and suppliers)', 'action', NULL, 706);
INSERT IGNORE INTO role_permissions (role_id, perm, allowed)
SELECT r.id, p.perm, 0 FROM roles r JOIN permissions p ON p.perm = 'payments.edit' WHERE r.slug = 'staff';
