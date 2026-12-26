<?php
/**
 * The app's side of service jobs, warranty claims, units at the company and labels (app 1.79): svc_* and label_* actions of admin/api/mobile.php.
 * What a job is and does: includes/service_jobs.php; warranty and the company: includes/warranty.php; labels: includes/party_labels.php.
 */
require_once __DIR__ . '/party_labels.php';

/** For the session: may this login open Service, and the customer's web addresses. null = not in this shop. */
function mobile_service_info(): ?array
{
    return service_on() && can('service.view') ? ['manage' => can('service.manage'), 'kinds' => service_kinds(), 'kind' => service_kinds()[0]] : null;
}

function mobile_service_need(string $perm = 'service.view'): void
{
    if (!service_ready()) fail('It needs the database update (migration V075). Ask your software provider.', 409);
    if (!service_on()) fail('Warranty claims are switched off. Switch them on in Settings → Company.');
    mobile_need($perm);
}

function mobile_service_row(array $j): array
{
    return ['id' => (int) $j['id'], 'no' => $j['job_no'], 'code' => service_code_show($j['track_code']), 'status' => $j['status'], 'label' => service_status($j['status'], $j['kind'])[0], 'kind' => $j['kind'],
            'web' => $j['source'] === 'web', 'name' => $j['cust_name'], 'phone' => (string) $j['cust_phone'], 'email' => (string) $j['cust_email'], 'customer_id' => (int) $j['customer_id'],
            'device' => service_device($j), 'brand' => (string) $j['brand'], 'model' => (string) $j['model'], 'imei' => (string) $j['imei'], 'need' => $j['service_need'], 'at' => $j['created_at'],
            'promised' => (string) $j['promised_on'], 'estimate' => $j['estimate'] === null ? null : fnum($j['estimate']),
            'warranty_until' => (string) $j['warranty_until'], 'warranty' => $j['kind'] === 'warranty' ? warranty_state($j['warranty_until'], substr($j['received_at'] ?: $j['created_at'], 0, 10)) : ''];
}

/** A unit at the company, or what came back. */
function mobile_claim_row(array $c): array
{
    return ['id' => (int) $c['id'], 'no' => $c['claim_no'], 'job_id' => (int) $c['job_id'], 'job_no' => (string) $c['job_no'], 'customer' => (string) $c['cust_name'], 'product' => $c['product'], 'serial' => (string) $c['serial_out'],
            'company' => $c['company'], 'ref' => (string) $c['ref_no'], 'courier' => (string) $c['courier'], 'sent_on' => $c['sent_on'], 'note' => (string) $c['note_out'], 'days' => (int) $c['days'], 'late' => !$c['back_on'] && $c['days'] > CLAIM_LATE_DAYS,
            'outcome' => (string) $c['outcome'], 'result' => $c['outcome'] ? CLAIM_OUTCOMES[$c['outcome']][0] : '', 'new' => (string) $c['serial_in'], 'amount' => (float) $c['amount'], 'back_on' => (string) $c['back_on'], 'note_back' => (string) $c['note_back'], 'by' => (string) $c['by_name']];
}

/** One job with everything its screen shows. */
function mobile_service_full(array $j, array $U): array
{
    $id = (int) $j['id']; [$r, $own] = $j['status'] === 'declined' ? service_reason($j) : ['', ''];
    $rec = $j['kind'] === 'warranty' ? warranty_unit_of($j['imei'], (int) $j['item_id']) : null;
    return mobile_service_row($j) + ['item_id' => (int) $j['item_id'], 'bill_no' => (string) $j['bill_no'], 'sold_on' => (string) $j['sold_on'],
        'record' => $rec ? ['text' => $rec['text'], 'invoice_id' => $rec['invoice_id'], 'supplier_id' => $rec['supplier_id']] : null,   // what the shop's own bills say about the serial number
        'claims' => array_map('mobile_claim_row', claims_of_job($id)), 'can_send' => in_array($j['status'], ['received', 'repairing', 'waiting', 'back'], true) && !one("SELECT 1 FROM service_claims WHERE job_id = ? AND back_on IS NULL", [$id]),
        'comments' => (string) $j['comments'], 'accessories' => (string) $j['accessories'], 'staff_note' => (string) $j['staff_note'], 'reason' => $r, 'reason_note' => $own,
        'events' => array_map(fn($e) => ['status' => $e['status'], 'label' => service_status($e['status'], $j['kind'])[0], 'note' => (string) $e['note'], 'by' => (string) $e['by_name'], 'at' => $e['created_at']], service_events($id)),
        'files' => array_map(fn($f) => ['id' => (int) $f['id'], 'video' => $f['kind'] === 'video', 'name' => (string) $f['title'], 'mb' => round($f['bytes'] / 1048576, 1)]
            + ($f['kind'] === 'photo' ? ['thumb' => 'data:image/jpeg;base64,' . base64_encode(bill_file_jpeg_bytes((string) scalar("SELECT data FROM service_job_files WHERE id = ?", [$f['id']]), true))] : []), service_files($id)),
        'link' => service_track_url($j['track_code'], $j['kind']), 'wa_text' => service_wa_text($j),
        // the email of this status: sent (when), or none for this status
        'mail' => in_array($j['status'], SERVICE_MAILS, true) ? ['sent' => (string) $j['mailed_' . $j['status']]] : null,
        'next' => array_map(fn($s) => [$s, service_status($s, $j['kind'])[0]], service_next($j['status'])), 'can_delete' => service_can_delete($j, $U)];
}

/** The answer after a change: the job, and what became of the email. */
function mobile_service_done(int $id, array $U, bool|string|null $mail): never
{
    out(['ok' => true, 'id' => $id, 'job' => mobile_service_full(service_job($id, $U), $U), 'mailed' => $mail === true, 'warn' => is_string($mail) ? $mail : '']);
}

function mobile_service_action(string $a, array $U): void
{
    if ($a === 'label_info' || $a === 'label_find') {
        if (!serials_imei() && !service_on()) fail('These labels are for mobile phone shops.', 404);
        if ($a === 'label_find') out(['ok' => true, 'found' => party_label_find((string) in('code'), $U)]);
        if (!isset(LABEL_KINDS[(string) in('kind')])) fail('This label is not known.');
        $L = party_label((string) in('kind'), (int) in('id'), $U);
        if (!$L) fail('Not found, or not allowed for your login.', 404);
        unset($L['back']);
        out(['ok' => true, 'svg' => 'data:image/svg+xml;base64,' . base64_encode(barcode_svg($L['code']))] + $L);
    }
    if (!str_starts_with($a, 'svc_')) return;
    mobile_service_need(in_array($a, ['svc_list', 'svc_get', 'svc_photo', 'svc_claims'], true) ? 'service.view' : 'service.manage');
    service_kind((string) in('kind'));   // which list or form of a shop that has both
    $job = function () use ($U): array { return service_job((int) in('id'), $U) ?? fail('Service job not found.', 404); };
    try {
        switch ($a) {
        case 'svc_list':
            $rows = service_jobs($U, (string) in('f'), (string) in('q'), 300, service_kind());
            $n = service_counts($U, service_kind());
            out(['ok' => true, 'rows' => array_map('mobile_service_row', $rows), 'counts' => (object) $n, 'open' => array_sum(array_intersect_key($n, array_flip(SERVICE_OPEN))),
                 'statuses' => array_map(fn($k) => [$k, service_status($k)[0]], array_keys(SERVICE_STATUS)), 'away' => claims_counts($U)['out']]);

        case 'svc_get':
            out(['ok' => true, 'job' => mobile_service_full($job(), $U)]);

        case 'svc_form':   // what the form and the decline sheet offer
            out(['ok' => true, 'needs' => service_needs(service_kind()), 'brands' => service_kind() === 'phone' ? SERVICE_BRANDS : [], 'reasons' => service_reasons(service_kind()), 'reasons_of' => ['phone' => SERVICE_REASONS, 'warranty' => WARRANTY_REASONS],
                 'suppliers' => array_map(fn($r) => ['id' => (int) $r['id'], 'name' => $r['name']], claim_suppliers()), 'outcomes' => array_map(fn($o) => $o[0], CLAIM_OUTCOMES),
                 'customers' => can('customers.view') ? array_map(fn($r) => ['id' => (int) $r['id'], 'name' => $r['name'], 'phone' => (string) $r['phone']],
                     all("SELECT id, name, phone FROM customers WHERE active = 1 AND " . party_sql('customer', 'id') . " ORDER BY name")) : []]);

        case 'svc_save':   // take in a phone, or correct a job
            $was = (int) in('id') ? $job() : null; $kind = $was['kind'] ?? service_kind();
            $f = service_clean(['item_id' => in('item_id'), 'bill_no' => in('bill_no'), 'sold_on' => in('sold_on'), 'warranty_until' => in('warranty_until'), 'cust_name' => in('cust_name'), 'cust_phone' => in('cust_phone'), 'cust_email' => in('cust_email'), 'brand' => in('brand'), 'model' => in('model'), 'imei' => in('imei'),
                'service_need' => in('service_need'), 'comments' => in('comments'), 'accessories' => in('accessories'), 'estimate' => in('estimate'), 'promised_on' => in('promised_on'), 'staff_note' => in('staff_note')], false, $kind);
            $cust = (int) in('customer_id');
            if ($cust && (!party_allowed('customer', $cust) || !scalar("SELECT id FROM customers WHERE id = ?", [$cust]))) fail('Customer not found.');
            if ($was) {
                $id = (int) $was['id'];
                if ($kind === 'warranty') $f = warranty_fill($f);
                update('service_jobs', $f + ['customer_id' => $cust ?: service_customer_of($f['cust_phone'])], 'id = :id', ['id' => $id]);
                mobile_service_done($id, $U, null);
            }
            [$id, $new] = service_add($f, ['customer_id' => $cust, 'created_by' => (int) $U['id'], 'client_uuid' => (string) in('uuid')]);
            mobile_service_done($id, $U, $new ? service_notify($id) : null);

        case 'svc_status':
            $id = (int) $job()['id'];
            service_set_status($id, (string) in('to'), ['note' => (string) in('note'), 'reason' => (string) in('reason'), 'from' => (string) in('from'), 'user' => (int) $U['id']]);
            mobile_service_done($id, $U, service_notify($id));

        case 'svc_lookup':   // a serial number, bill number or product name in the shop's records
            out(['ok' => true, 'rows' => warranty_lookup((string) in('q'))]);

        case 'svc_claims':   // units at the company, and what came back
            $n = claims_counts($U); $f = (string) in('f', 'out') ?: 'out';
            out(['ok' => true, 'rows' => array_map('mobile_claim_row', claims_list($U, $f, (string) in('q'))), 'counts' => $n, 'late_days' => CLAIM_LATE_DAYS,
                 'filters' => array_merge([['out', 'At the company', $n['out']]], array_map(fn($k) => [$k, CLAIM_OUTCOMES[$k][0], $n[$k]], array_keys(CLAIM_OUTCOMES)), [['all', 'All', $n['out'] + $n['back']]])]);

        case 'svc_claim_send':
            $j = (int) in('id') ? $job() : null;
            $c = claim_send(array_combine($K = ['product', 'item_id', 'serial', 'supplier_id', 'company', 'ref_no', 'courier', 'sent_on', 'note', 'uuid'], array_map(fn($k) => (string) in($k), $K)), $j, $U);
            if ($j) mobile_service_done((int) $j['id'], $U, null);
            out(['ok' => true, 'id' => $c]);

        case 'svc_claim_back':
        case 'svc_claim_undo':
        case 'svc_claim_off':
            $j = (int) in('id') ? $job() : null; $cid = (int) in('claim_id');
            $c = claim_get($cid, $U) ?? ($j ? (array_column(claims_of_job((int) $j['id']), null, 'id')[$cid] ?? null) : null);
            if (!$c) fail('This entry was not found.', 404);
            if ($a === 'svc_claim_back') claim_back($cid, array_combine($K = ['outcome', 'serial_in', 'amount', 'back_on', 'note'], array_map(fn($k) => (string) in($k), $K)), $U);
            else claim_undo($cid, $a === 'svc_claim_off', $U);
            if ($j) mobile_service_done((int) $j['id'], $U, null);
            out(['ok' => true]);

        case 'svc_mail':
            $j = $job();
            if (!$j['cust_email']) fail('This job has no email address. Add it with Edit.');
            if (!in_array($j['status'], SERVICE_MAILS, true)) fail('No email goes with this status.');
            mobile_service_done((int) $j['id'], $U, service_notify((int) $j['id'], true));

        case 'svc_file_add':
            $id = (int) $job()['id'];
            file_from_data_url((string) in('file'), (string) in('name'), fn(string $tmp, string $name) => service_file_add($id, $tmp, $name, (int) $U['id']));
            out(['ok' => true, 'job' => mobile_service_full(service_job($id, $U), $U)]);

        case 'svc_file_del':
            $id = (int) $job()['id'];
            service_file_drop($id, (int) in('file_id'));
            out(['ok' => true, 'job' => mobile_service_full(service_job($id, $U), $U)]);

        case 'svc_photo':   // one photo, big; a video opens by a signed link
            $j = $job();
            $f = one("SELECT id, kind, data FROM service_job_files WHERE id = ? AND job_id = ?", [(int) in('file_id'), $j['id']]);
            if (!$f) fail('It was removed.', 404);
            out(['ok' => true] + ($f['kind'] === 'video' ? ['url' => pdf_url('svc', (int) $f['id'], (int) $U['tid'])] : ['photo' => 'data:image/jpeg;base64,' . base64_encode((string) $f['data'])]));

        case 'svc_delete':
            $j = $job();
            if (!service_can_delete($j, $U)) fail('Only the admin can delete a job that was taken in.', 403);
            service_delete((int) $j['id']);
            out(['ok' => true]);
        }
    } catch (PDOException $e) { throw $e; }
    catch (RuntimeException $e) { fail($e->getMessage()); }
}
