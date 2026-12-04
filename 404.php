<?php
/**
 * The server's own "not found" / "forbidden" page (ErrorDocument in .htaccess): any address with no file behind it,
 * on every site and inside a company (/<code>/…). Needs no database.
 */
require_once __DIR__ . '/config/config.php';
require_once __DIR__ . '/includes/error_page.php';
if ((int) ($_SERVER['REDIRECT_STATUS'] ?? 404) === 403) {
    error_page(403, 'Not allowed', 'This part of the site is private.', error_links());
}
error_page(404, 'Page not found', 'The address may be mistyped, or the page has moved. Check the address, or use one of these:', error_links());
