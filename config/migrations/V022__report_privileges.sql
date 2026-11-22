-- V022 Reports menu: Sales, Customer, Purchase and Expenses reports (charts, filters, Excel / PDF / image downloads),
-- each with its own privilege, plus one for downloading reports.
INSERT INTO permissions (perm, module, module_label, module_icon, label, description, kind, pages, sort) VALUES
  ('reports.view',      'reports', 'Reports', 'bi-bar-chart', 'Business summary', 'Profit & loss, daily sale, GST and payment-mode summary', 'page', 'admin/reports/index.php', 1100),
  ('reports.sales',     'reports', 'Reports', 'bi-bar-chart', 'Sales report', 'Bills, sales trend, products, payment modes, by customer', 'page', 'admin/reports/sales.php', 1103),
  ('reports.customers', 'reports', 'Reports', 'bi-bar-chart', 'Customer report', 'Customer-wise sales, collections, dues and ageing', 'page', 'admin/reports/customers.php', 1104),
  ('reports.purchases', 'reports', 'Reports', 'bi-bar-chart', 'Purchase report', 'Purchase bills, suppliers, categories, payments due', 'page', 'admin/reports/purchases.php', 1105),
  ('reports.expenses',  'reports', 'Reports', 'bi-bar-chart', 'Expenses report', 'Expenses by category, mode and month', 'page', 'admin/reports/expenses.php', 1106),
  ('reports.export',    'reports', 'Reports', 'bi-bar-chart', 'Download reports', 'Excel, PDF and image downloads of report charts and tables', 'action', NULL, 1107)
ON DUPLICATE KEY UPDATE module = VALUES(module), module_label = VALUES(module_label), module_icon = VALUES(module_icon), label = VALUES(label),
  description = VALUES(description), kind = VALUES(kind), pages = VALUES(pages), sort = VALUES(sort);

-- Each role starts the way it fits: a new report is off for a role that may not open Reports, or may not see that
-- area (customers / purchases / expenses). Change it any time in Settings → Users → Roles & privileges.
INSERT IGNORE INTO role_permissions (role_id, perm, allowed)
SELECT r.id, n.perm, 0 FROM roles r JOIN (
  SELECT 'reports.sales' perm, 'bills.view' area UNION ALL SELECT 'reports.customers', 'customers.view'
  UNION ALL SELECT 'reports.purchases', 'purchases.view' UNION ALL SELECT 'reports.expenses', 'expenses.view'
  UNION ALL SELECT 'reports.export', 'reports.view') n
WHERE EXISTS (SELECT 1 FROM role_permissions d WHERE d.role_id = r.id AND d.allowed = 0 AND d.perm IN ('reports.view', n.area));
