<?php
require_once __DIR__ . '/includes/auth.php';
require_once __DIR__ . '/includes/functions.php';

// brand-new install (no tables or no login yet): run the setup wizard first
try { $needSetup = (int) scalar("SELECT COUNT(*) FROM users") === 0; } catch (Throwable $e) { $needSetup = true; }
if ($needSetup) redirect('install.php');
if (current_user()) redirect('invoices/quick.php');

$error = '';
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    if (login_attempt(trim(post('username')), post('password'))) {
        redirect('invoices/quick.php');
    }
    $error = 'Invalid username or password.';
}
$HU = url('assets/hope-ui/');
?>
<!doctype html>
<html lang="en" dir="ltr">
<head>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width, initial-scale=1, shrink-to-fit=no">
<title>Sign In &middot; <?= e(company_name()) ?></title>
<?= favicon_tags() ?><link rel="stylesheet" href="<?= $HU ?>css/core/libs.min.css">
<link rel="stylesheet" href="<?= $HU ?>css/hope-ui.min.css?v=4.0.0">
<link rel="stylesheet" href="<?= $HU ?>css/custom.min.css?v=4.0.0">
<link href="https://cdn.jsdelivr.net/npm/bootstrap-icons@1.11.3/font/bootstrap-icons.min.css" rel="stylesheet">
<link rel="stylesheet" href="<?= $HU ?>css/dark.min.css?v=4.0.0">
<link href="<?= url('assets/css/app.css') ?>" rel="stylesheet">
<link href="<?= url('assets/css/theme.css') ?>" rel="stylesheet">
<script src="<?= url('assets/js/theme.js') ?>"></script>
</head>
<body>
<div class="wrapper">
  <section class="login-content">
    <div class="row m-0 align-items-center bg-white vh-100">
      <div class="col-md-6">
        <div class="row justify-content-center">
          <div class="col-md-10">
            <div class="card card-transparent shadow-none d-flex justify-content-center mb-0 auth-card">
              <div class="card-body">
                <a href="#" class="navbar-brand d-flex align-items-center mb-4">
                  <img src="<?= e(company_logo_url() ?: url('assets/img/logo-mark.svg')) ?>" alt="" style="height:48px;max-width:170px;object-fit:contain">
                  <h4 class="logo-title ms-3 mb-0"><?= e(company_name()) ?></h4>
                </a>
                <h2 class="mb-2">Sign In</h2>
                <p>Login to manage billing &amp; stock.</p>
                <?php if ($error): ?>
                  <div class="alert alert-danger py-2"><?= e($error) ?></div>
                <?php endif; ?>
                <form method="post">
                  <div class="row">
                    <div class="col-lg-12">
                      <div class="form-group">
                        <label for="username" class="form-label">Username</label>
                        <input type="text" class="form-control" id="username" name="username" value="<?= e(trim((string) ($_POST['username'] ?? get('u')))) ?>" <?= get('u') ? '' : 'autofocus' ?> required>
                      </div>
                    </div>
                    <div class="col-lg-12">
                      <div class="form-group">
                        <label for="password" class="form-label">Password</label>
                        <input type="password" class="form-control" id="password" name="password" <?= get('u') ? 'autofocus' : '' ?> required>
                      </div>
                    </div>
                  </div>
                  <div class="d-flex justify-content-center mt-2">
                    <button type="submit" class="btn btn-primary w-100">Sign In</button>
                  </div>
                </form>
              </div>
            </div>
          </div>
        </div>
      </div>
      <div class="col-md-6 d-none d-md-block p-0 vh-100 overflow-hidden">
        <img src="<?= $HU ?>images/auth/01.png" class="img-fluid gradient-main w-100 h-100" style="object-fit:cover" alt="images">
      </div>
    </div>
  </section>
</div>
<script src="<?= $HU ?>js/core/libs.min.js"></script>
</body>
</html>
