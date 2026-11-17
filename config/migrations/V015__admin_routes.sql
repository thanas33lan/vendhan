-- Every back-end page now lives under admin/ (admin/invoices/quick.php, admin/settings/index.php, admin/login.php …);
-- the app root only serves the public website. Point each privilege's pages at the new paths.
UPDATE permissions
   SET pages = REGEXP_REPLACE(REPLACE(pages, ' ', ''), '(^|,)(?!admin/)', '$1admin/')
 WHERE pages IS NOT NULL AND pages <> '';
