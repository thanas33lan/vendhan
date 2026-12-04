-- V045 Delete requests (includes/delete_requests.php): "Delete" in the mobile app no longer deletes at once. It asks;
-- the purchase / customer / supplier / product stays as it is, marked "Delete requested" on the website, and the top
-- bar shows reviewers how many wait (admin/deletions/index.php): delete for good, hide when already used, or keep.
CREATE TABLE IF NOT EXISTS delete_requests (
  id            INT AUTO_INCREMENT PRIMARY KEY,
  kind          VARCHAR(20) NOT NULL,                       -- purchase, customer, supplier, item
  record_id     BIGINT NOT NULL,
  label         VARCHAR(200) NOT NULL,                      -- what it was when asked (reads well after it is gone)
  reason        VARCHAR(250) NULL DEFAULT NULL,
  via           VARCHAR(10) NOT NULL DEFAULT 'app',
  requested_by  INT NULL DEFAULT NULL,
  requested_at  DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  status        VARCHAR(12) NOT NULL DEFAULT 'pending',     -- pending, deleted, hidden, kept, cancelled
  reviewed_by   INT NULL DEFAULT NULL,
  reviewed_at   DATETIME NULL DEFAULT NULL,
  review_note   VARCHAR(250) NULL DEFAULT NULL,
  INDEX (status),
  INDEX (kind, record_id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

INSERT IGNORE INTO permissions (perm, module, module_label, module_icon, label, description, kind, pages, sort) VALUES
  ('deletions.review', 'settings', 'Settings', 'bi-sliders', 'Review delete requests', 'See what the app asked to delete; delete for good, hide or keep', 'action', NULL, 1215);

-- like deleting purchase bills: off for Staff until the admin switches it on
INSERT IGNORE INTO role_permissions (role_id, perm, allowed)
SELECT r.id, p.perm, 0 FROM roles r JOIN permissions p ON p.perm = 'deletions.review' WHERE r.slug = 'staff';
