<?php
/**
 * Photos with a payment (V068, table payment_files): the signed receipt, a G-Pay / bank screenshot … of money received from or
 * given to a customer (kind 'customer', customer_payments) or a supplier (kind 'supplier', supplier_payments). Added while the
 * payment is saved or later, on the website and in the app. Kept as resized JPEG, shown only to signed-in users who may see
 * that customer / supplier. A deleted payment takes its photos with it (payment_files_drop()).
 */
require_once __DIR__ . '/bill_files.php';   // party_file_jpeg(), bill_file_jpeg_bytes()

const PAYMENT_FILES_MAX = 5;

function payment_files_ready(): bool
{
    static $ok = null;
    if ($ok === null) {
        try { q("SELECT id FROM payment_files LIMIT 0"); $ok = true; } catch (PDOException $e) { $ok = false; }
    }
    return $ok;
}

function payment_files_table(string $kind): string { return $kind === 'supplier' ? 'supplier_payments' : 'customer_payments'; }

/** The payment with its party ('party_id'), or null. */
function payment_files_payment(string $kind, int $id): ?array
{
    return one("SELECT *, " . ($kind === 'supplier' ? 'supplier_id' : 'customer_id') . " party_id FROM " . payment_files_table($kind) . " WHERE id = ?", [$id]) ?: null;
}

function payment_files_can_view(string $kind): bool
{
    return $kind === 'supplier' ? can('suppliers.view') || can('suppliers.pay') : can('customers.view');
}
function payment_files_can_add(string $kind): bool
{
    return $kind === 'supplier' ? can('suppliers.pay') : can('payments.receive') || can('payments.pay');
}
function payment_files_can_delete(): bool
{
    require_once __DIR__ . '/payment_edit.php';
    return payments_can_edit() || can('payments.delete');
}

/** Photos of a payment (without the image data). */
function payment_files(string $kind, int $paymentId): array
{
    if (!payment_files_ready()) return [];
    return all("SELECT id, width, height, bytes, created_at FROM payment_files WHERE kind = ? AND payment_id = ? ORDER BY id", [$kind, $paymentId]);
}

/** How many photos the payments of one customer / supplier have: [payment id => n]. */
function payment_files_counts(string $kind, int $partyId): array
{
    if (!payment_files_ready()) return [];
    $col = $kind === 'supplier' ? 'supplier_id' : 'customer_id';
    $out = [];
    foreach (all("SELECT f.payment_id, COUNT(*) n FROM payment_files f JOIN " . payment_files_table($kind) . " p ON p.id = f.payment_id
                  WHERE f.kind = ? AND p.$col = ? GROUP BY f.payment_id", [$kind, $partyId]) as $r) $out[(int) $r['payment_id']] = (int) $r['n'];
    return $out;
}

/** Saves one picture file with a payment. Throws a readable message. */
function payment_file_add(string $kind, int $paymentId, string $tmp, ?int $userId): int
{
    if (!payment_files_ready()) throw new RuntimeException('Payment photos need a database update: run php tools/migrate.php.');
    if ((int) scalar("SELECT COUNT(*) FROM payment_files WHERE kind = ? AND payment_id = ?", [$kind, $paymentId]) >= PAYMENT_FILES_MAX) {
        throw new RuntimeException('At most ' . PAYMENT_FILES_MAX . ' photos with a payment.');
    }
    $j = party_file_jpeg($tmp);
    return (int) insert('payment_files', ['kind' => $kind, 'payment_id' => $paymentId, 'width' => $j['width'], 'height' => $j['height'],
        'bytes' => strlen($j['data']), 'data' => $j['data'], 'created_by' => $userId]);
}

/** A "data:image/…;base64,…" picture (from the app) with a payment. */
function payment_file_add_data(string $kind, int $paymentId, string $dataUrl, ?int $userId): int
{
    if (!preg_match('#^data:image/(jpeg|png|webp);base64,#', $dataUrl, $m)) throw new RuntimeException('The photo did not arrive — try again.');
    $bin = base64_decode(substr($dataUrl, strlen($m[0])), true);
    if ($bin === false || $bin === '') throw new RuntimeException('The photo did not arrive — try again.');
    $tmp = tempnam(sys_get_temp_dir(), 'pph');
    try { file_put_contents($tmp, $bin); return payment_file_add($kind, $paymentId, $tmp, $userId); }
    finally { @unlink($tmp); }
}

/** The photos posted in $_FILES[$field] (multiple). Returns [saved count, problems]. The payment itself is already safe. */
function payment_files_save_upload(string $kind, int $paymentId, string $field, ?int $userId): array
{
    if (!payment_files_ready() || empty($_FILES[$field]['name'])) return [0, []];
    $f = $_FILES[$field];
    $saved = 0; $problems = [];
    foreach ((array) $f['name'] as $i => $name) {
        $err = ((array) $f['error'])[$i] ?? UPLOAD_ERR_NO_FILE; $tmp = ((array) $f['tmp_name'])[$i] ?? '';
        if ($err === UPLOAD_ERR_NO_FILE || $name === '') continue;
        try {
            if ($err !== UPLOAD_ERR_OK) throw new RuntimeException(in_array($err, [UPLOAD_ERR_INI_SIZE, UPLOAD_ERR_FORM_SIZE], true) ? 'too big for the server' : 'upload failed');
            if (!is_uploaded_file($tmp)) throw new RuntimeException('upload failed');
            payment_file_add($kind, $paymentId, $tmp, $userId);
            $saved++;
        } catch (Throwable $e) { $problems[] = mb_substr(basename((string) $name), 0, 80) . ': ' . $e->getMessage(); }
    }
    return [$saved, $problems];
}

/** Website: saves the photos posted with a payment form and tells about the ones that failed. */
function payment_files_from_form(string $kind, int $paymentId, int $userId): void
{
    foreach (payment_files_save_upload($kind, $paymentId, 'pay_photos', $userId)[1] as $bad) flash('Payment saved, but a photo was not: ' . e($bad), 'warning');
}

/** The payment made together with a purchase ("Paid now"), or 0. */
function purchase_entry_payment_id(int $purchaseId): int
{
    return (int) scalar("SELECT id FROM supplier_payments WHERE purchase_id = ? AND note = 'Paid with purchase entry' ORDER BY id LIMIT 1", [$purchaseId]);
}

/** Website: the receipt / G-Pay photos posted with a purchase go with the payment made with it. */
function payment_files_from_purchase(int $purchaseId, int $userId): void
{
    if (!array_filter((array) ($_FILES['pay_photos']['name'] ?? []))) return;
    if ($pay = purchase_entry_payment_id($purchaseId)) payment_files_from_form('supplier', $pay, $userId);
    else flash('The payment photo was not kept: no amount was entered as paid now.', 'warning');
}

function payment_file_delete(string $kind, int $paymentId, int $fileId): bool
{
    return payment_files_ready() && q("DELETE FROM payment_files WHERE kind = ? AND payment_id = ? AND id = ?", [$kind, $paymentId, $fileId])->rowCount() > 0;
}

/** Call after payments were deleted: photos whose payment is gone go too. */
function payment_files_drop(string $kind): void
{
    if (payment_files_ready()) q("DELETE f FROM payment_files f LEFT JOIN " . payment_files_table($kind) . " p ON p.id = f.payment_id WHERE f.kind = ? AND p.id IS NULL", [$kind]);
}

/** "Add photo" row for a payment form (the form needs enctype="multipart/form-data"). */
function payment_files_input_html(): string
{
    return payment_files_ready() ? photo_box_html('pay_photos[]', PAYMENT_FILES_MAX, 'Add photo', 'Receipt or G-Pay screenshot (optional)') : '';
}

/** Camera button of a payment row: how many photos it has, opens them (and adding more). '' when there is nothing to see or add. */
function payment_files_button(string $kind, int $paymentId, int $n): string
{
    if (!payment_files_ready() || !payment_files_can_view($kind) || (!$n && !payment_files_can_add($kind))) return '';
    return '<a class="btn btn-sm ' . ($n ? 'btn-outline-primary' : 'btn-outline-secondary') . ' text-nowrap" href="' . e(url('admin/party/payment_photos.php?kind=' . $kind . '&id=' . $paymentId)) . '" title="'
        . ($n ? $n . ' photo' . ($n > 1 ? 's' : '') . ' with this payment' : 'Add a photo to this payment') . '"><i class="bi ' . ($n ? 'bi-images' : 'bi-camera') . '"></i>' . ($n ? ' ' . $n : '') . '</a>';
}
