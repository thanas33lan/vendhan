<?php
require_once __DIR__ . '/includes/db.php';
require_once __DIR__ . '/includes/functions.php';

$done = [];
$err  = null;

try {
    // 1. Run schema
    $fresh = !scalar("SELECT COUNT(*) FROM information_schema.tables WHERE table_schema = DATABASE() AND table_name = 'invoices'");
    $sql = file_get_contents(__DIR__ . '/config/schema.sql');
    db()->exec($sql);
    $done[] = 'Tables created / verified.';
    require_once __DIR__ . '/includes/migrate.php';
    if ($fresh) {
        // schema.sql already contains every migration: record them as applied
        $n = migrations_baseline();
        $done[] = "Database schema is current ($n migrations recorded).";
    } elseif ($pending = migrations_pending()) {
        $done[] = count($pending) . ' database migration(s) pending — run: php tools/migrate.php';
    }

    // 2. Seed default settings
    $defaults = [
        'company_name'    => 'Vendhan Auto Spares',
        'company_address' => '',
        'company_phone'   => '',
        'company_gstin'   => '',
        'company_state'   => 'Tamil Nadu',
        'company_state_code' => '33',
        'country_code'    => '91',
        'invoice_prefix'  => 'VAS',
        'quote_prefix'    => 'QT',
        'invoice_terms'   => 'Goods once sold will not be taken back. Warranty as per manufacturer.',
        'bank_details'    => '',
        'low_stock_only_active' => '1',
        'service_msg_oil'     => "Hello {name}, your vehicle {vehicle} is due for an ENGINE OIL change on {due}. Please visit {company}. Call {phone}.",
        'service_msg_battery' => "Hello {name}, the BATTERY on your vehicle {vehicle} is due for a check-up around {due}. Visit {company} for a free test. Call {phone}.",
        'service_msg_tyre'    => "Hello {name}, TYRE rotation / check for your vehicle {vehicle} is due on {due}. Visit {company}. Call {phone}.",
        'service_msg_general' => "Hello {name}, your vehicle {vehicle} is due for service on {due}. Please visit {company}. Call {phone}.",
        'due_msg'             => "Hello {name}, this is a gentle reminder from {company}. Your pending balance is Rs.{amount}. Kindly clear it at your convenience. Thank you!",
    ];
    foreach ($defaults as $k => $v) {
        q("INSERT IGNORE INTO settings (k, v) VALUES (?, ?)", [$k, $v]);
    }
    $done[] = 'Default settings seeded.';

    // 3. Seed expense categories
    foreach (['Rent', 'Salary', 'Electricity', 'Transport', 'Tea / Food', 'Stationery', 'Repairs', 'Misc'] as $c) {
        q("INSERT IGNORE INTO expense_categories (name) VALUES (?)", [$c]);
    }
    $done[] = 'Expense categories seeded.';

    // 4. Create admin if none
    $hasUser = (int) scalar("SELECT COUNT(*) FROM users");
    if ($hasUser === 0) {
        if ($_SERVER['REQUEST_METHOD'] === 'POST') {
            $name = trim(post('name')) ?: 'Administrator';
            $un   = trim(post('username'));
            $pw   = post('password');
            if (strlen($un) < 3 || strlen($pw) < 4) {
                throw new RuntimeException('Username must be 3+ chars and password 4+ chars.');
            }
            insert('users', [
                'name' => $name,
                'username' => $un,
                'password_hash' => password_hash($pw, PASSWORD_DEFAULT),
                'role' => 'admin',
            ]);
            $done[] = "Admin user '$un' created.";
            $hasUser = 1;
        }
    }
} catch (Throwable $ex) {
    $err = $ex->getMessage();
}
?>
<!doctype html>
<html><head><meta charset="utf-8"><title>Install · Vendhan Billing</title>
<link href="https://cdn.jsdelivr.net/npm/bootstrap@5.3.3/dist/css/bootstrap.min.css" rel="stylesheet"></head>
<body class="bg-light">
<div class="container" style="max-width:560px;margin-top:5vh">
  <h3 class="mb-3">Vendhan Spare Parts Billing — Setup</h3>
  <?php if ($err): ?><div class="alert alert-danger"><?= e($err) ?></div><?php endif; ?>
  <ul class="list-group mb-3">
    <?php foreach ($done as $d): ?><li class="list-group-item">✅ <?= e($d) ?></li><?php endforeach; ?>
  </ul>
  <?php if (empty($err) && (int) scalar("SELECT COUNT(*) FROM users") === 0): ?>
    <div class="card"><div class="card-body">
      <h5>Create admin account</h5>
      <form method="post">
        <div class="mb-2"><label class="form-label">Full name</label><input class="form-control" name="name" value="Administrator"></div>
        <div class="mb-2"><label class="form-label">Username</label><input class="form-control" name="username" required></div>
        <div class="mb-3"><label class="form-label">Password</label><input class="form-control" name="password" type="text" required></div>
        <button class="btn btn-primary w-100">Create & finish</button>
      </form>
    </div></div>
  <?php elseif (empty($err)): ?>
    <div class="alert alert-success">Setup complete.</div>
    <a class="btn btn-primary" href="<?= url('login.php') ?>">Go to login →</a>
    <p class="text-muted mt-3 small">For security, delete <code>install.php</code> now.</p>
  <?php endif; ?>
</div>
</body></html>
