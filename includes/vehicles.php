<?php
/**
 * Many vehicles per customer (a school with 5 buses, a transport company …): table customer_vehicles (V026).
 * customers.vehicle_no / vehicle_model always hold the FIRST vehicle, so every older screen, search and PDF that reads
 * them keeps working. Before the database update only that one vehicle exists.
 */
require_once __DIR__ . '/functions.php';

function vehicles_ready(): bool
{
    static $ok = null;
    if ($ok === null) {
        try { q("SELECT id FROM customer_vehicles LIMIT 0"); $ok = true; } catch (PDOException $e) { $ok = false; }
    }
    return $ok;
}

function vehicle_no_clean(?string $v): string
{
    return mb_substr(strtoupper(preg_replace('/\s+/', ' ', trim((string) $v))), 0, 20);
}

/** A customer's vehicles: [['vehicle_no' => …, 'model' => …], …] (first = main). */
function customer_vehicles(int $customerId): array
{
    if (vehicles_ready()) {
        $rows = all("SELECT vehicle_no, model FROM customer_vehicles WHERE customer_id = ? ORDER BY sort, id", [$customerId]);
        if ($rows) return $rows;
    }
    $c = one("SELECT vehicle_no, vehicle_model FROM customers WHERE id = ?", [$customerId]);
    return $c && trim((string) $c['vehicle_no']) !== '' ? [['vehicle_no' => $c['vehicle_no'], 'model' => $c['vehicle_model']]] : [];
}

/** Vehicles of many customers at once: [customer id => ['TN45 AB 1234', …]]. */
function customer_vehicles_map(array $customerIds): array
{
    $ids = array_values(array_unique(array_filter(array_map('intval', $customerIds))));
    if (!$ids || !vehicles_ready()) return [];
    $map = [];
    foreach (all("SELECT customer_id, vehicle_no FROM customer_vehicles WHERE customer_id IN (" . implode(',', $ids) . ") ORDER BY sort, id") as $r) {
        $map[(int) $r['customer_id']][] = $r['vehicle_no'];
    }
    return $map;
}

/**
 * Rows posted by the form (vehicle_no[] / vehicle_model[]) → clean, without blanks or repeats.
 * Returns [['vehicle_no' => …, 'model' => …], …].
 */
function vehicles_from_post(array $nos, array $models): array
{
    $out = []; $seen = [];
    foreach ($nos as $i => $no) {
        $no = vehicle_no_clean($no);
        if ($no === '' || isset($seen[$no])) continue;
        $seen[$no] = true;
        $out[] = ['vehicle_no' => $no, 'model' => mb_substr(trim((string) ($models[$i] ?? '')), 0, 80) ?: null];
    }
    return $out;
}

/** Save a customer's vehicles (replaces the list). The first one is also kept in customers.vehicle_no / vehicle_model. */
function save_customer_vehicles(int $customerId, array $vehicles): void
{
    $first = $vehicles[0] ?? null;
    q("UPDATE customers SET vehicle_no = ?, vehicle_model = ? WHERE id = ?", [$first['vehicle_no'] ?? null, $first['model'] ?? null, $customerId]);
    if (!vehicles_ready()) return;
    q("DELETE FROM customer_vehicles WHERE customer_id = ?", [$customerId]);
    foreach ($vehicles as $i => $v) insert('customer_vehicles', ['customer_id' => $customerId, 'vehicle_no' => $v['vehicle_no'], 'model' => $v['model'], 'sort' => $i]);
}

/** Add one vehicle to a customer if it is new (e.g. typed on a bill). */
function add_customer_vehicle(int $customerId, ?string $vehicleNo, ?string $model = null): void
{
    $no = vehicle_no_clean($vehicleNo);
    if ($no === '') return;
    $list = customer_vehicles($customerId);
    if (in_array($no, array_column($list, 'vehicle_no'), true)) return;
    $list[] = ['vehicle_no' => $no, 'model' => $model];
    save_customer_vehicles($customerId, $list);
}

/** SQL piece that also matches any of a customer's vehicles: " OR EXISTS (…)" with one ? for the LIKE pattern. '' before V026. */
function vehicle_search_sql(string $alias = 'c', string $param = '?'): string
{
    return vehicles_ready() ? " OR EXISTS (SELECT 1 FROM customer_vehicles cv WHERE cv.customer_id = $alias.id AND cv.vehicle_no LIKE $param)" : '';
}

/** The +/- vehicle list for the customer form. */
function vehicles_input_html(array $vehicles, bool $withModel = true): string
{
    if (!$vehicles) $vehicles = [['vehicle_no' => '', 'model' => '']];
    $multi = vehicles_ready();
    ob_start(); ?>
    <div class="veh-list" data-veh-list>
      <?php foreach ($vehicles as $i => $v): ?>
        <div class="veh-row">
          <span class="veh-n"><?= $i + 1 ?></span>
          <input class="form-control text-uppercase" name="vehicle_no[]" value="<?= e($v['vehicle_no']) ?>" maxlength="20" placeholder="TN45 AB 1234">
          <?php if ($withModel): ?><input class="form-control" name="vehicle_model[]" value="<?= e($v['model']) ?>" maxlength="80" placeholder="Model (optional)"><?php else: ?><input type="hidden" name="vehicle_model[]" value="<?= e($v['model']) ?>"><?php endif; ?>
          <?php if ($multi): ?><button type="button" class="btn btn-outline-danger veh-del" data-veh-del title="Remove this vehicle"><i class="bi bi-dash-lg"></i></button><?php endif; ?>
        </div>
      <?php endforeach; ?>
    </div>
    <?php if ($multi): ?>
      <button type="button" class="btn btn-sm btn-outline-primary mt-2" data-veh-add><i class="bi bi-plus-lg"></i> Add vehicle</button>
      <span class="small text-muted ms-2" data-veh-count></span>
      <script>
      (() => {
        const list = document.querySelector('[data-veh-list]'), add = document.querySelector('[data-veh-add]'), cnt = document.querySelector('[data-veh-count]');
        const renumber = () => { const rows = list.querySelectorAll('.veh-row');
          rows.forEach((r, i) => r.querySelector('.veh-n').textContent = i + 1);
          cnt.textContent = rows.length > 1 ? rows.length + ' vehicles · the first is the main one' : ''; };
        add.addEventListener('click', () => {
          const r = list.querySelector('.veh-row').cloneNode(true);
          r.querySelectorAll('input').forEach(i => i.value = '');
          list.appendChild(r); renumber(); r.querySelector('input').focus();
        });
        list.addEventListener('click', ev => {
          const b = ev.target.closest('[data-veh-del]'); if (!b) return;
          const rows = list.querySelectorAll('.veh-row');
          if (rows.length === 1) rows[0].querySelectorAll('input').forEach(i => i.value = '');   // keep one empty row
          else b.closest('.veh-row').remove();
          renumber();
        });
        renumber();
      })();
      </script>
    <?php else: ?>
      <div class="small text-muted mt-1">More than one vehicle per customer needs a database update: run <code>php tools/migrate.php</code>.</div>
    <?php endif; ?>
    <?php return (string) ob_get_clean();
}
