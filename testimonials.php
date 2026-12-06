<?php
/**
 * Approved app reviews as JSON for the product website's testimonials strip (codewemedia.com, billora page).
 * Only what the owner approved (admin/licence/reviews.php); no ids, no contact details. Public, cached 10 minutes.
 *   GET → {"ok":true,"count":n,"average":4.6,"reviews":[{rating, comment, name, shop, city, date}]}
 */
define('LICENCE_NO_GUARD', true);
require_once __DIR__ . '/includes/owner_messages.php';
header('Content-Type: application/json; charset=utf-8');
header('Access-Control-Allow-Origin: *');
header('Cache-Control: public, max-age=600');
header('X-Robots-Tag: noindex');
try {
    $rows = licence_is_server() ? reviews_public(40) : [];
    $avg = $rows ? round(array_sum(array_column($rows, 'rating')) / count($rows), 1) : null;
    echo json_encode(['ok' => true, 'count' => count($rows), 'average' => $avg, 'reviews' => $rows], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
} catch (Throwable $e) {
    echo json_encode(['ok' => true, 'count' => 0, 'average' => null, 'reviews' => []]);
}
