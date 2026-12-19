<?php
/**
 * Shared pieces of the Reports pages (admin/reports/*.php): page head, filter bar, KPI cards, chart cards with
 * Excel · PDF · Image downloads, and day / week / month buckets for trend charts.
 * The browser side is assets/js/reports.js (ApexCharts + exports). Tables marked data-export="Title" get a filter box
 * and the same downloads automatically.
 */

/** Start a report page: title, subtitle, print button, and the export meta for file names. */
// The heading gets the page's menu icon (gradient + motion) from theme.js, like every other page; $icon is kept for callers.
function rk_head(string $title, string $icon, string $sub, array $R): void
{
    $canExport = can('reports.export'); ?>
<script>window.RK_META = <?= json_encode(['company' => company_name(), 'period' => $R['label'], 'report' => $title], JSON_UNESCAPED_UNICODE | JSON_HEX_TAG) ?>;</script>
<?php if (!$canExport): ?><style>.rk-dl { display: none !important; }</style><?php endif; ?>
<div class="d-flex flex-wrap justify-content-between align-items-center gap-2 mb-3">
  <div><h4 class="mb-0"><?= e($title) ?></h4><div class="small text-muted"><?= e($sub) ?> · <strong><?= e($R['label']) ?></strong></div></div>
  <div class="d-flex gap-2 d-print-none"><button class="btn btn-outline-primary" onclick="window.print()"><i class="bi bi-printer"></i> Print</button></div>
</div>
<div class="d-none d-print-block mb-2"><strong><?= e(company_name()) ?></strong> — <?= e($title) ?> · <?= e($R['label']) ?></div>
<?php }

/** Filter bar: always the date range; $fields = extra controls (HTML). Reset keeps nothing. */
function rk_filters(array $R, string $fields = '', string $reset = ''): void
{ ?>
<div class="card mb-3 d-print-none"><div class="card-body py-2"><form class="row g-2 align-items-end rk-form">
  <?= date_range_field($R, 'Period') ?>
  <?= $fields ?>
  <div class="col-auto"><button class="btn btn-primary"><i class="bi bi-funnel"></i> Apply</button>
    <?php if ($reset !== ''): ?><a class="btn btn-outline-secondary" href="<?= e($reset) ?>" title="Clear filters"><i class="bi bi-x-lg"></i></a><?php endif; ?></div>
  <div class="col-12"><?= date_range_chips($R) ?></div>
</form></div></div>
<?php }

/** <select> filter. $opts = [value => label]; '' = all. */
function rk_select(string $name, string $label, array $opts, string $allLabel = 'All', bool $search = false, string $width = '170px'): string
{
    $cur = (string) get($name, '');
    $h = '<div class="col-auto"><label class="form-label">' . e($label) . '</label><select class="form-select' . ($search ? ' js-search' : '') . '" name="' . e($name) . '" style="min-width:' . e($width) . '">'
       . '<option value="">' . e($allLabel) . '</option>';
    foreach ($opts as $v => $l) $h .= '<option value="' . e((string) $v) . '"' . ((string) $v === $cur && $cur !== '' ? ' selected' : '') . '>' . e($l) . '</option>';
    return $h . '</select></div>';
}

/** Text filter (bill no., name …). */
function rk_text(string $name, string $label, string $placeholder = '', string $width = '170px'): string
{
    return '<div class="col-auto"><label class="form-label">' . e($label) . '</label><input class="form-control" name="' . e($name) . '" value="' . e((string) get($name, '')) . '" placeholder="' . e($placeholder) . '" style="width:' . e($width) . '"></div>';
}

/** KPI cards: [[label, value-html, note, class], …] */
function rk_kpis(array $cards): void
{ ?>
<div class="row g-3 mb-3">
  <?php foreach ($cards as $c): [$label, $value] = $c; $note = $c[2] ?? ''; $cls = $c[3] ?? ''; ?>
  <div class="col-6 col-md-4 col-xl"><div class="card stat-card h-100 mb-0"><div class="card-body">
    <div class="stat-label"><?= e($label) ?></div><div class="stat-value <?= e($cls) ?>"><?= $value ?></div>
    <?php if ($note !== ''): ?><div class="small text-muted"><?= $note ?></div><?php endif; ?>
  </div></div></div>
  <?php endforeach; ?>
</div>
<?php }

/** A chart card: title, Excel / PDF / Image buttons and the chart box (drawn by rkChart() in reports.js). */
function rk_chart(string $id, string $title, string $hint = ''): string
{
    return '<div class="card h-100 mb-0 rk-card"><div class="card-header d-flex align-items-center gap-2 py-2"><div class="fw-semibold me-auto">' . e($title)
        . ($hint !== '' ? ' <span class="small text-muted fw-normal">' . e($hint) . '</span>' : '') . '</div>'
        . rk_download_menu('data-rk-chart="' . e($id) . '"')
        . '</div><div class="card-body pt-1 pb-2"><div class="rk-chart" id="' . e($id) . '"></div></div></div>';
}

/** "Download as ▾" button with Excel / PDF / Image. $attr goes on each item (which chart); tables get the same menu from reports.js. */
function rk_download_menu(string $attr): string
{
    $i = fn($k, $ic, $cls, $t) => '<li><button type="button" class="dropdown-item" ' . $attr . ' data-k="' . $k . '"><i class="bi ' . $ic . ' ' . $cls . ' me-2"></i>' . $t . '</button></li>';
    return '<div class="dropdown rk-dl d-print-none"><button type="button" class="btn btn-sm btn-outline-primary dropdown-toggle" data-bs-toggle="dropdown" aria-expanded="false">'
        . '<i class="bi bi-download"></i> Download as</button><ul class="dropdown-menu dropdown-menu-end">'
        . $i('excel', 'bi-file-earmark-excel', 'text-success', 'Excel (.xlsx)') . $i('pdf', 'bi-file-earmark-pdf', 'text-danger', 'PDF') . $i('image', 'bi-image', 'text-primary', 'Image (PNG)')
        . '</ul></div>';
}

/** Trend grouping for a range: 'day' up to ~2 months, 'month' beyond (or ?by=day|week|month). */
function rk_group(array $R): string
{
    $by = get('by');
    if (in_array($by, ['day', 'week', 'month'], true)) return $by;
    $f = $R['from'] ?: (string) scalar("SELECT MIN(invoice_date) FROM invoices") ?: today();
    $t = $R['to'] ?: today();
    return (strtotime($t) - strtotime($f)) / 86400 > 62 ? 'month' : 'day';
}

/** SQL expression that buckets a DATE column by $by (day: Y-m-d, week: Monday's Y-m-d, month: Y-m). */
function rk_bucket_sql(string $col, string $by): string
{
    return match ($by) {
        'month' => "DATE_FORMAT($col, '%Y-%m')",
        'week'  => "DATE_FORMAT(DATE_SUB($col, INTERVAL WEEKDAY($col) DAY), '%Y-%m-%d')",
        default => "DATE_FORMAT($col, '%Y-%m-%d')",
    };
}

/** Every bucket from..to (so days / months with no sales show as 0). Keys as rk_bucket_sql, values = display labels. */
function rk_buckets(array $R, string $by, string $firstDataDate = ''): array
{
    $f = $R['from'] ?: ($firstDataDate ?: today());
    $t = $R['to'] ?: today();
    $out = [];
    $d = strtotime($by === 'month' ? date('Y-m-01', strtotime($f)) : ($by === 'week' ? date('Y-m-d', strtotime('monday this week', strtotime($f))) : $f));
    $end = strtotime($t);
    for ($i = 0; $d <= $end && $i < 1200; $i++) {
        if ($by === 'month') { $out[date('Y-m', $d)] = date('M Y', $d); $d = strtotime('+1 month', $d); }
        elseif ($by === 'week') { $out[date('Y-m-d', $d)] = 'Wk ' . date('d M', $d); $d = strtotime('+7 days', $d); }
        else { $out[date('Y-m-d', $d)] = date('d M', $d); $d = strtotime('+1 day', $d); }
    }
    return $out;
}

/** Group-by selector for trend charts. */
function rk_by_field(string $by): string
{
    return rk_select('by', 'Trend by', ['day' => 'Day', 'week' => 'Week', 'month' => 'Month'], 'Auto', false, '110px');
}

/** Rows keyed by bucket -> series arrays aligned to $buckets. $cols = [column => label]. */
function rk_series(array $buckets, array $rows, array $cols, string $key = 'b'): array
{
    $by = [];
    foreach ($rows as $r) $by[$r[$key]] = $r;
    $out = [];
    foreach ($cols as $c => $label) {
        $out[] = ['name' => $label, 'data' => array_map(fn($b) => round((float) ($by[$b][$c] ?? 0), 2), array_keys($buckets))];
    }
    return $out;
}

/** JSON for inline chart scripts. */
function rk_json($v): string
{
    return json_encode($v, JSON_UNESCAPED_UNICODE | JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT);
}

/** Page scripts: reports.js (after the footer's ApexCharts). */
function rk_scripts(): string
{
    return '<script src="' . url('assets/js/reports.js') . '?v=' . filemtime(APP_ROOT . '/assets/js/reports.js') . '"></script>';
}
