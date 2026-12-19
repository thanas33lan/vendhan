<?php
/**
 * Photos and PDFs with a reminder (V071, table reminder_files): the cheque, front and back, the supplier's bill … Added on the
 * reminder's form, on the website and in the app. Shown only to signed-in users who may see that reminder. When a one-time
 * reminder is settled, its photos are kept with the payment too (reminder_files_to_payment()).
 */
require_once __DIR__ . '/payment_files.php';   // + bill_files.php, party_files.php

const REMINDER_FILES_MAX = 5;

function reminder_files_ready(): bool
{
    static $ok = [];
    $k = function_exists('tenant_prefix') ? tenant_prefix() : '';
    if (!isset($ok[$k])) { try { q("SELECT id FROM reminder_files LIMIT 0"); $ok[$k] = true; } catch (PDOException $e) { $ok[$k] = false; } }
    return $ok[$k];
}

/** May this login see the reminder: its own customer / supplier, or one it made. */
function task_reminder_visible(array $r): bool
{
    if (!party_scoped() || (int) $r['created_by'] === (int) current_user()['id']) return true;
    if ($r['customer_id']) return party_allowed('customer', (int) $r['customer_id']);
    return $r['supplier_id'] && party_allowed('supplier', (int) $r['supplier_id']);
}

/** Files of a reminder (without the data); pdf = 1 for a PDF. */
function reminder_files(int $reminderId): array
{
    if (!reminder_files_ready() || $reminderId <= 0) return [];
    return all("SELECT id, title, width, height, bytes, created_at, LEFT(data, 5) = 0x255044462D AS pdf FROM reminder_files WHERE reminder_id = ? ORDER BY id", [$reminderId]);
}

/** How many files each reminder has: [reminder id => n]. */
function reminder_files_counts(): array
{
    return reminder_files_ready() ? array_map('intval', array_column(all("SELECT reminder_id, COUNT(*) n FROM reminder_files GROUP BY reminder_id"), 'n', 'reminder_id')) : [];
}

/** Saves one picture or PDF file with a reminder. Throws a readable message. */
function reminder_file_add(int $reminderId, string $tmp, string $title, ?int $userId): int
{
    if (!reminder_files_ready()) throw new RuntimeException('Photos with a reminder need a database update: run php tools/migrate.php.');
    if ((int) scalar("SELECT COUNT(*) FROM reminder_files WHERE reminder_id = ?", [$reminderId]) >= REMINDER_FILES_MAX) throw new RuntimeException('At most ' . REMINDER_FILES_MAX . ' files with a reminder.');
    $f = file_photo_or_pdf($tmp);
    return (int) insert('reminder_files', ['reminder_id' => $reminderId, 'title' => mb_substr($title !== '' ? $title : 'photo.jpg', 0, 150),
        'width' => $f['width'], 'height' => $f['height'], 'bytes' => strlen($f['data']), 'data' => $f['data'], 'created_by' => $userId]);
}

/** Website: the files posted with the reminder's form ($_FILES['task_files']) and the ones ticked to remove. Returns the problems. */
function reminder_files_from_form(int $reminderId, int $userId): array
{
    if (!reminder_files_ready()) return [];
    foreach ((array) post('remove_file', []) as $fid) reminder_file_delete($reminderId, (int) $fid);
    return upload_each('task_files', fn($tmp, $name) => reminder_file_add($reminderId, $tmp, $name, $userId))[1];
}

function reminder_file_delete(int $reminderId, int $fileId): bool
{
    return reminder_files_ready() && q("DELETE FROM reminder_files WHERE reminder_id = ? AND id = ?", [$reminderId, $fileId])->rowCount() > 0;
}

/** Call after reminders were deleted: files whose reminder is gone go too. */
function reminder_files_drop(): void
{
    if (reminder_files_ready()) q("DELETE f FROM reminder_files f LEFT JOIN task_reminders t ON t.id = f.reminder_id WHERE t.id IS NULL");
}

/** A one-time reminder was settled: its photos (the cheque …) are kept with the payment too, as far as there is room. PDFs stay with the reminder. */
function reminder_files_to_payment(int $reminderId, string $kind, int $paymentId): void
{
    if (!reminder_files_ready() || !payment_files_ready() || scalar("SELECT status FROM task_reminders WHERE id = ?", [$reminderId]) !== 'done') return;
    $room = PAYMENT_FILES_MAX - (int) scalar("SELECT COUNT(*) FROM payment_files WHERE kind = ? AND payment_id = ?", [$kind, $paymentId]);
    if ($room > 0) q("INSERT INTO payment_files (kind, payment_id, width, height, bytes, data, created_by)
        SELECT ?, ?, width, height, bytes, data, created_by FROM reminder_files WHERE reminder_id = ? AND LEFT(data, 5) <> 0x255044462D ORDER BY id LIMIT $room", [$kind, $paymentId, $reminderId]);
}

/** "Add photo / PDF" on the website's reminder form, with the files it has (tick = remove). */
function reminder_files_input_html(int $reminderId): string
{
    if (!reminder_files_ready()) return '';
    return photo_box_html('task_files[]', REMINDER_FILES_MAX, 'Add photo / PDF', 'The cheque, a bill …', '', bill_file_pdf_max())
        . party_files_thumbs_html(reminder_files($reminderId), true, 'admin/reminders/file.php');
}
