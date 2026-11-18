-- "Edit bills": change the lines, discounts, notes and payment of a saved bill (number, date and customer stay).
-- admin/invoices/edit.php checks bills.create or bills.edit itself, so it is no longer tied to one privilege.
INSERT IGNORE INTO permissions (perm, module, module_label, module_icon, label, description, kind, pages, sort) VALUES
  ('bills.edit', 'bills', 'Billing', 'bi-receipt', 'Edit saved bills', 'Add / remove items on a bill; the bill date stays', 'action', NULL, 204);
UPDATE permissions SET sort = 205 WHERE perm = 'bills.delete';
UPDATE permissions SET pages = NULL WHERE perm = 'bills.create';

-- like cancelling, editing a saved bill is off for Staff until the admin switches it on
INSERT IGNORE INTO role_permissions (role_id, perm, allowed)
SELECT r.id, 'bills.edit', 0 FROM roles r WHERE r.slug = 'staff';
