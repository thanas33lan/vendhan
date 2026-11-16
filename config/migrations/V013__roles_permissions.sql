-- Roles and privileges. Everything lives in the database:
--   permissions       the catalogue: one row per page or action (module, label, kind). `pages` = the PHP pages this
--                     privilege opens (checked automatically when the page loads).
--   roles             admin / staff (built in) + any roles the admin adds.
--   role_permissions  explicit allow / deny per role. NO ROW = ALLOWED (every privilege is on until switched off).
-- users.role holds the role's slug.

CREATE TABLE IF NOT EXISTS permissions (
  perm         VARCHAR(60) PRIMARY KEY,
  module       VARCHAR(40) NOT NULL,
  module_label VARCHAR(60) NOT NULL,
  module_icon  VARCHAR(40) NOT NULL DEFAULT 'bi-grid',
  label        VARCHAR(120) NOT NULL,
  description  VARCHAR(255) DEFAULT NULL,
  kind         ENUM('page','action') NOT NULL DEFAULT 'action',
  pages        VARCHAR(400) DEFAULT NULL,
  sort         INT NOT NULL DEFAULT 0
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

CREATE TABLE IF NOT EXISTS roles (
  id          INT AUTO_INCREMENT PRIMARY KEY,
  slug        VARCHAR(40) NOT NULL UNIQUE,
  name        VARCHAR(60) NOT NULL,
  description VARCHAR(255) DEFAULT NULL,
  is_system   TINYINT(1) NOT NULL DEFAULT 0,
  created_at  DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

CREATE TABLE IF NOT EXISTS role_permissions (
  role_id    INT NOT NULL,
  perm       VARCHAR(60) NOT NULL,
  allowed    TINYINT(1) NOT NULL DEFAULT 1,
  updated_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  PRIMARY KEY (role_id, perm)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

ALTER TABLE users MODIFY role VARCHAR(40) NOT NULL DEFAULT 'staff';

INSERT IGNORE INTO roles (slug, name, description, is_system) VALUES
  ('admin', 'Admin', 'Owner — everything allowed unless you switch it off', 1),
  ('staff', 'Staff', 'Counter staff — billing, stock and customers', 1);

INSERT INTO permissions (perm, module, module_label, module_icon, label, description, kind, pages, sort) VALUES
  ('dashboard.view',     'dashboard', 'Dashboard',  'bi-speedometer2',    'Open the Dashboard', 'Sales, collections and dues at a glance', 'page', 'index.php', 100),

  ('bills.quick',        'bills',     'Billing',    'bi-receipt',         'Quick Bill', 'The fast billing screen', 'page', 'invoices/quick.php', 200),
  ('bills.view',         'bills',     'Billing',    'bi-receipt',         'Bill list, bill view & PDF', 'See saved bills, print and download them', 'page', 'invoices/index.php,invoices/view.php,invoices/pdf.php', 201),
  ('bills.create',       'bills',     'Billing',    'bi-receipt',         'Save new bills', 'Full bill form, and saving from Quick Bill', 'action', 'invoices/edit.php', 202),
  ('bills.price_save',   'bills',     'Billing',    'bi-receipt',         'Save a new product price from a bill', 'The "Save price" option on bill lines', 'action', NULL, 203),
  ('bills.delete',       'bills',     'Billing',    'bi-receipt',         'Cancel / delete bills', 'Puts the stock back', 'action', NULL, 204),

  ('daybills.view',      'daybills',  'Day Bills',  'bi-calendar-check',  'Day Bills page', 'Direct-customer receipts of the day', 'page', 'invoices/day_bills.php,invoices/day_bill_pdf.php', 300),
  ('daybills.close',     'daybills',  'Day Bills',  'bi-calendar-check',  'Close a day bill', 'Makes the GST invoice for the day', 'action', NULL, 301),

  ('quotes.view',        'quotes',    'Quotations', 'bi-file-earmark-text', 'Quotation list & view', NULL, 'page', 'quotations/index.php,quotations/view.php', 400),
  ('quotes.create',      'quotes',    'Quotations', 'bi-file-earmark-text', 'Create quotations', NULL, 'action', NULL, 401),
  ('quotes.edit',        'quotes',    'Quotations', 'bi-file-earmark-text', 'Edit quotations', NULL, 'action', NULL, 402),
  ('quotes.status',      'quotes',    'Quotations', 'bi-file-earmark-text', 'Mark accepted / rejected', NULL, 'action', NULL, 403),
  ('quotes.convert',     'quotes',    'Quotations', 'bi-file-earmark-text', 'Convert a quotation to a bill', 'Reduces stock', 'action', NULL, 404),

  ('items.view',         'items',     'Stock',      'bi-box-seam',        'Stock list & item history', 'Products, stock levels, movement history', 'page', 'items/index.php,items/ledger.php,items/price_seen.php', 500),
  ('items.create',       'items',     'Stock',      'bi-box-seam',        'Add products', 'Item form and "Add new product" while billing', 'action', NULL, 501),
  ('items.edit',         'items',     'Stock',      'bi-box-seam',        'Edit products & prices', NULL, 'action', NULL, 502),
  ('items.adjust',       'items',     'Stock',      'bi-box-seam',        'Adjust stock', 'Correct the stock count by hand', 'action', 'items/adjust.php', 503),
  ('items.import',       'items',     'Stock',      'bi-box-seam',        'Import products from CSV', NULL, 'action', 'items/import.php', 504),
  ('items.cost',         'items',     'Stock',      'bi-box-seam',        'See purchase (cost) prices', 'Buy price, stock value and supplier price alerts', 'action', NULL, 505),

  ('purchases.view',     'purchases', 'Purchases',  'bi-truck',           'Purchase list & view', NULL, 'page', 'purchases/index.php,purchases/view.php,purchases/bill_image.php', 600),
  ('purchases.create',   'purchases', 'Purchases',  'bi-truck',           'Enter purchases', 'Adds stock and updates buy prices', 'action', 'purchases/edit.php', 601),
  ('purchases.scan',     'purchases', 'Purchases',  'bi-truck',           'Purchase from bill photo', NULL, 'action', 'purchases/scan.php,purchases/scan_review.php', 602),

  ('customers.view',     'customers', 'Customers',  'bi-people',          'Customer list, ledger & statement', NULL, 'page', 'customers/index.php,customers/view.php,customers/statement_pdf.php', 700),
  ('customers.create',   'customers', 'Customers',  'bi-people',          'Add customers', NULL, 'action', NULL, 701),
  ('customers.edit',     'customers', 'Customers',  'bi-people',          'Edit customers', NULL, 'action', NULL, 702),
  ('payments.receive',   'customers', 'Customers',  'bi-people',          'Receive payments', 'From the customer page and the bill page', 'action', NULL, 703),
  ('payments.pay',       'customers', 'Customers',  'bi-people',          'Pay money to a customer', NULL, 'action', NULL, 704),
  ('payments.delete',    'customers', 'Customers',  'bi-people',          'Delete received / paid amounts', NULL, 'action', NULL, 705),
  ('goods.create',       'customers', 'Customers',  'bi-people',          'Record goods from a customer', NULL, 'action', NULL, 706),
  ('goods.edit',         'customers', 'Customers',  'bi-people',          'Edit goods entries', NULL, 'action', NULL, 707),
  ('goods.delete',       'customers', 'Customers',  'bi-people',          'Delete goods entries', NULL, 'action', NULL, 708),

  ('suppliers.view',     'suppliers', 'Suppliers',  'bi-building',        'Supplier list & ledger', NULL, 'page', 'suppliers/index.php,suppliers/view.php', 800),
  ('suppliers.create',   'suppliers', 'Suppliers',  'bi-building',        'Add suppliers', NULL, 'action', NULL, 801),
  ('suppliers.edit',     'suppliers', 'Suppliers',  'bi-building',        'Edit suppliers', NULL, 'action', NULL, 802),
  ('suppliers.pay',      'suppliers', 'Suppliers',  'bi-building',        'Pay suppliers', NULL, 'action', NULL, 803),

  ('expenses.view',      'expenses',  'Expenses',   'bi-cash-stack',      'Expenses page', NULL, 'page', 'expenses/index.php', 900),
  ('expenses.add',       'expenses',  'Expenses',   'bi-cash-stack',      'Add expenses', NULL, 'action', NULL, 901),
  ('expenses.delete',    'expenses',  'Expenses',   'bi-cash-stack',      'Delete expenses', NULL, 'action', NULL, 902),

  ('reminders.view',     'reminders', 'Reminders',  'bi-whatsapp',        'Reminders page', 'Payment-due and service reminders', 'page', 'reminders/index.php', 1000),
  ('reminders.send',     'reminders', 'Reminders',  'bi-whatsapp',        'Send reminders & update them', 'WhatsApp reminders, mark done / cancelled', 'action', 'reminders/mark_sent.php', 1001),

  ('reports.view',       'reports',   'Reports',    'bi-bar-chart',       'Reports', 'Sales, purchase, profit and stock reports', 'page', 'reports/index.php', 1100),
  ('reports.gst',        'reports',   'Reports',    'bi-bar-chart',       'GST Monthly & GST export', NULL, 'page', 'reports/gst_month.php,reports/gst_export.php', 1101),

  ('settings.view',      'settings',  'Settings',   'bi-sliders',         'Open Settings', NULL, 'page', 'settings/index.php', 1200),
  ('settings.company',   'settings',  'Settings',   'bi-sliders',         'Company & invoice details', 'Name, GSTIN, logo, bank, prefixes', 'action', NULL, 1201),
  ('settings.messages',  'settings',  'Settings',   'bi-sliders',         'WhatsApp message templates', NULL, 'action', NULL, 1202),
  ('settings.categories','settings',  'Settings',   'bi-sliders',         'Expense categories', NULL, 'action', NULL, 1203),
  ('settings.users',     'settings',  'Settings',   'bi-sliders',         'Users, roles & privileges', 'Add users, reset passwords, change what each role may do', 'action', 'settings/roles.php', 1204)
ON DUPLICATE KEY UPDATE module = VALUES(module), module_label = VALUES(module_label), module_icon = VALUES(module_icon), label = VALUES(label),
  description = VALUES(description), kind = VALUES(kind), pages = VALUES(pages), sort = VALUES(sort);

-- Staff keeps exactly what it could do before roles existed (these were admin-only).
INSERT IGNORE INTO role_permissions (role_id, perm, allowed)
SELECT r.id, p.perm, 0 FROM roles r JOIN permissions p
WHERE r.slug = 'staff' AND p.perm IN ('bills.delete', 'payments.delete', 'goods.edit', 'goods.delete', 'expenses.delete',
  'settings.view', 'settings.company', 'settings.messages', 'settings.categories', 'settings.users');
