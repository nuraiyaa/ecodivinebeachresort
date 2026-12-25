<?php
// admin/maintenance.php
// Secret URL-only Admin-Protected Website ON/OFF (Downtime Mode) Control Page
// Access directly via URL: /admin/maintenance.php (never linked on frontend)

if (!ob_get_level()) {
    ob_start();
}

if (session_status() === PHP_SESSION_NONE) {
    $cookieParams = session_get_cookie_params();
    session_set_cookie_params([
        'lifetime' => $cookieParams['lifetime'],
        'path'     => '/',
        'domain'   => $cookieParams['domain'],
        'secure'   => isset($_SERVER['HTTPS']) && $_SERVER['HTTPS'] === 'on',
        'httponly' => true,
        'samesite' => 'Lax',
    ]);
    session_start();
}

if (!headers_sent()) {
    header('X-Robots-Tag: noindex, nofollow');
    header('Cache-Control: no-store, no-cache, must-revalidate, max-age=0');
    header('Pragma: no-cache');
}

require_once __DIR__ . '/includes/maintenance_helper.php';
date_default_timezone_set('Asia/Dhaka');

// Attempt optional DB connection safely (never fatal if DB is intentionally offline during maintenance)
$conn = null;
try {
    mysqli_report(MYSQLI_REPORT_ERROR | MYSQLI_REPORT_STRICT);
    if (is_file(__DIR__ . '/includes/db.local.php')) {
        require_once __DIR__ . '/includes/db.local.php';
    } else {
        $servername = getenv('DB_HOST') ?: 'localhost';
        $username   = getenv('DB_USER') ?: 'root';
        $password   = getenv('DB_PASS') !== false ? getenv('DB_PASS') : '';
        $dbname     = getenv('DB_NAME') ?: 'ecodivine';
        $conn = new mysqli($servername, $username, $password, $dbname);
        $conn->set_charset('utf8mb4');
    }
} catch (Throwable $e) {
    $conn = null;
}

/**
 * Fetch admin accounts (id, name, username, password, role) when DB is reachable.
 */
function fetchAdminPasswordRecords($conn): array
{
    if (!($conn instanceof mysqli)) {
        return [];
    }
    $records = [];
    try {
        $res = $conn->query("SELECT id, name, username, password, role FROM admins ORDER BY id ASC");
        if ($res) {
            while ($row = $res->fetch_assoc()) {
                if (!empty($row['password'])) {
                    $records[] = $row;
                }
            }
        }
    } catch (Throwable $e) {
        return [];
    }
    return $records;
}

/**
 * Verify entered protected password against custom hash (if set) or admin account passwords.
 * Also refreshes cached_admin_hashes so recovery still works if MySQL goes offline later.
 */
function verifyMaintenancePassword(string $inputPassword, $conn, array &$state): array
{
    if ($inputPassword === '') {
        return ['ok' => false, 'actor' => null, 'source' => null];
    }

    // 1. If a dedicated custom protected password has been configured, check it first
    if (!empty($state['custom_password_hash'])) {
        if (password_verify($inputPassword, (string)$state['custom_password_hash'])) {
            return ['ok' => true, 'actor' => 'Protected Admin Key', 'source' => 'custom'];
        }
        return ['ok' => false, 'actor' => null, 'source' => null];
    }

    // 2. Otherwise verify against active admin account passwords from DB
    $admins = fetchAdminPasswordRecords($conn);
    if (!empty($admins)) {
        $hashes = [];
        $matchedActor = null;
        foreach ($admins as $adm) {
            $hashes[] = $adm['password'];
            if ($matchedActor === null && password_verify($inputPassword, $adm['password'])) {
                $matchedActor = $adm['name'] ?: ($adm['username'] ?: 'Admin');
            }
        }

        if ($matchedActor !== null) {
            $state['cached_admin_hashes'] = array_values(array_unique($hashes));
            saveMaintenanceState($state);
            return ['ok' => true, 'actor' => $matchedActor, 'source' => 'db'];
        }

        return ['ok' => false, 'actor' => null, 'source' => null];
    }

    // 3. Offline fallback if MySQL is temporarily down: check previously cached admin hashes
    foreach (($state['cached_admin_hashes'] ?? []) as $cachedHash) {
        if (is_string($cachedHash) && password_verify($inputPassword, $cachedHash)) {
            return ['ok' => true, 'actor' => 'Admin (Offline Fallback)', 'source' => 'cache'];
        }
    }

    return ['ok' => false, 'actor' => null, 'source' => null];
}

// Initialize CSRF & Brute-Force Rate Limiting
if (empty($_SESSION['maint_csrf_token'])) {
    $_SESSION['maint_csrf_token'] = bin2hex(random_bytes(32));
}
if (!isset($_SESSION['maint_attempts'])) {
    $_SESSION['maint_attempts'] = 0;
    $_SESSION['maint_lockout_until'] = 0;
}

// Idle session expiry (30 minutes)
if (!empty($_SESSION['eco_maint_auth'])) {
    $lastAct = (int)($_SESSION['eco_maint_last_activity'] ?? 0);
    if ($lastAct > 0 && (time() - $lastAct) > 1800) {
        unset($_SESSION['eco_maint_auth'], $_SESSION['eco_maint_actor'], $_SESSION['eco_maint_last_activity']);
        $authExpired = true;
    } else {
        $_SESSION['eco_maint_last_activity'] = time();
    }
}

$state       = getMaintenanceState();
$errorMsg    = !empty($authExpired) ? 'Control session expired due to inactivity. Please re-enter the protected password.' : '';
$successMsg  = '';

// Lock action via POST or GET logout
if (isset($_GET['action']) && $_GET['action'] === 'lock') {
    unset($_SESSION['eco_maint_auth'], $_SESSION['eco_maint_actor'], $_SESSION['eco_maint_last_activity']);
    $_SESSION['maint_csrf_token'] = bin2hex(random_bytes(32));
    header('Location: maintenance.php?locked=1');
    exit;
}

if (isset($_GET['locked']) && $_GET['locked'] === '1') {
    $successMsg = 'Page locked. Enter the admin protected password to manage site availability.';
}

// Handle POST requests
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $submittedCsrf = (string)($_POST['csrf_token'] ?? '');
    if (!hash_equals($_SESSION['maint_csrf_token'], $submittedCsrf)) {
        $errorMsg = 'Security validation failed. Please refresh and try again.';
    } else {
        $action = trim((string)($_POST['maint_action'] ?? ''));

        // A) Unlock Password Gate
        if ($action === 'unlock') {
            if ($_SESSION['maint_lockout_until'] > time()) {
                $wait = $_SESSION['maint_lockout_until'] - time();
                $errorMsg = "Too many failed password attempts. Please wait {$wait} seconds.";
            } else {
                $enteredPassword = (string)($_POST['admin_password'] ?? '');
                $verify = verifyMaintenancePassword($enteredPassword, $conn, $state);

                if ($verify['ok']) {
                    session_regenerate_id(true);
                    $_SESSION['maint_attempts']          = 0;
                    $_SESSION['maint_lockout_until']     = 0;
                    $_SESSION['eco_maint_auth']          = true;
                    $_SESSION['eco_maint_actor']         = $verify['actor'];
                    $_SESSION['eco_maint_last_activity'] = time();
                    $_SESSION['maint_csrf_token']        = bin2hex(random_bytes(32));
                    header('Location: maintenance.php');
                    exit;
                } else {
                    $_SESSION['maint_attempts']++;
                    if ($_SESSION['maint_attempts'] >= 5) {
                        $_SESSION['maint_lockout_until'] = time() + 180;
                        $errorMsg = 'Too many incorrect password attempts. Access locked for 3 minutes.';
                    } else {
                        $left = 5 - $_SESSION['maint_attempts'];
                        if ($conn === null && empty($state['custom_password_hash']) && empty($state['cached_admin_hashes'])) {
                            $errorMsg = 'Database is currently unreachable and no offline password key has been cached yet.';
                        } else {
                            $errorMsg = "Incorrect admin protected password. {$left} attempt(s) remaining.";
                        }
                    }
                }
            }
        }
        // B) Authenticated Controls
        elseif (!empty($_SESSION['eco_maint_auth'])) {
            $actor = $_SESSION['eco_maint_actor'] ?? 'Administrator';

            if ($action === 'set_site_status') {
                $targetStatus = ($_POST['target_status'] ?? '') === 'off'; // 'off' => maintenance enabled=true, 'on' => enabled=false
                $newMessage   = trim((string)($_POST['downtime_message'] ?? ''));
                if ($newMessage === '') {
                    $newMessage = ECO_DEFAULT_DOWNTIME_MESSAGE;
                }

                $state['enabled']    = $targetStatus;
                $state['message']    = $newMessage;
                $state['updated_at'] = date('Y-m-d H:i:s');
                $state['updated_by'] = $actor;

                if (saveMaintenanceState($state)) {
                    $successMsg = $targetStatus
                        ? 'Website is now OFF (Downtime mode active). Public pages and the login page are blocked.'
                        : 'Website is now ON (Live). All public pages and login are operating normally.';
                } else {
                    $errorMsg = 'Failed to write maintenance state file. Please check directory permissions on admin/includes/.';
                }
            } elseif ($action === 'save_message_only') {
                $newMessage = trim((string)($_POST['downtime_message'] ?? ''));
                if ($newMessage === '') {
                    $newMessage = ECO_DEFAULT_DOWNTIME_MESSAGE;
                }
                $state['message']    = $newMessage;
                $state['updated_at'] = date('Y-m-d H:i:s');
                $state['updated_by'] = $actor;

                if (saveMaintenanceState($state)) {
                    $successMsg = 'Downtime message updated successfully.';
                } else {
                    $errorMsg = 'Could not save downtime message.';
                }
            } elseif ($action === 'update_protected_password') {
                $currentPass = (string)($_POST['current_password'] ?? '');
                $newPass     = (string)($_POST['new_password'] ?? '');
                $confirmPass = (string)($_POST['confirm_password'] ?? '');

                $checkCurrent = verifyMaintenancePassword($currentPass, $conn, $state);
                if (!$checkCurrent['ok']) {
                    $errorMsg = 'Current protected password verification failed.';
                } elseif (strlen($newPass) < 6) {
                    $errorMsg = 'New protected password must be at least 6 characters long.';
                } elseif ($newPass !== $confirmPass) {
                    $errorMsg = 'New password and confirmation do not match.';
                } else {
                    $state['custom_password_hash'] = password_hash($newPass, PASSWORD_DEFAULT);
                    $state['updated_at']           = date('Y-m-d H:i:s');
                    $state['updated_by']           = $actor;
                    if (saveMaintenanceState($state)) {
                        $successMsg = 'Dedicated maintenance protected password has been saved.';
                    } else {
                        $errorMsg = 'Failed to save new protected password.';
                    }
                }
            } elseif ($action === 'reset_to_admin_password') {
                $currentPass  = (string)($_POST['current_password'] ?? '');
                $checkCurrent = verifyMaintenancePassword($currentPass, $conn, $state);
                if (!$checkCurrent['ok']) {
                    $errorMsg = 'Current password verification failed.';
                } elseif ($conn === null && empty($state['cached_admin_hashes'])) {
                    $errorMsg = 'Cannot revert to Admin Account passwords while database is unavailable.';
                } else {
                    $state['custom_password_hash'] = null;
                    $state['updated_at']           = date('Y-m-d H:i:s');
                    $state['updated_by']           = $actor;
                    if (saveMaintenanceState($state)) {
                        $successMsg = 'Reverted to using Admin Panel account passwords.';
                    } else {
                        $errorMsg = 'Failed to update password mode.';
                    }
                }
            } elseif ($action === 'lock') {
                unset($_SESSION['eco_maint_auth'], $_SESSION['eco_maint_actor'], $_SESSION['eco_maint_last_activity']);
                $_SESSION['maint_csrf_token'] = bin2hex(random_bytes(32));
                header('Location: maintenance.php?locked=1');
                exit;
            }
        }
    }
}

$state         = getMaintenanceState();
$isUnlocked    = !empty($_SESSION['eco_maint_auth']);
$isSiteOffline = !empty($state['enabled']);
$hasCustomPass = !empty($state['custom_password_hash']);
$csrfToken     = $_SESSION['maint_csrf_token'];
?>
<!DOCTYPE html>
<html lang="en">
<head>
  <meta charset="utf-8">
  <meta name="viewport" content="width=device-width, initial-scale=1">
  <meta name="robots" content="noindex, nofollow">
  <title>Site Control Gate &bull; Eco Divine Beach Resort</title>
  <link rel="icon" href="../favicon.png">
  <link rel="preconnect" href="https://fonts.googleapis.com">
  <link rel="preconnect" href="https://fonts.gstatic.com" crossorigin>
  <link href="https://fonts.googleapis.com/css2?family=Poppins:wght@300;400;500;600;700;800&display=swap" rel="stylesheet">
  <link href="https://cdn.jsdelivr.net/npm/bootstrap@5.3.2/dist/css/bootstrap.min.css" rel="stylesheet">
  <link href="https://cdnjs.cloudflare.com/ajax/libs/font-awesome/6.5.0/css/all.min.css" rel="stylesheet">
  <style>
    :root {
      --primary: #059669;
      --primary-dark: #047857;
      --danger: #dc2626;
      --bg-page: #f1f5f9;
      --border-soft: #e2e8f0;
      --text-dark: #0f172a;
      --text-muted: #64748b;
    }
    body {
      font-family: 'Poppins', -apple-system, BlinkMacSystemFont, "Segoe UI", Roboto, sans-serif;
      background: linear-gradient(145deg, #f8fafc 0%, #eef2f6 100%);
      color: var(--text-dark);
      min-height: 100vh;
    }
    .gate-card {
      max-width: 450px;
      width: 100%;
      background: #ffffff;
      border: 1px solid var(--border-soft);
      border-radius: 22px;
      box-shadow: 0 20px 50px rgba(15, 23, 42, 0.08);
      padding: 38px 32px;
    }
    .control-shell {
      max-width: 960px;
      margin: 0 auto;
      padding: 28px 16px 48px;
    }
    .panel-card {
      background: #ffffff;
      border: 1px solid var(--border-soft);
      border-radius: 18px;
      box-shadow: 0 8px 24px rgba(15, 23, 42, 0.04);
    }
    .status-hero {
      border-radius: 18px;
      padding: 26px;
      border: 1.5px solid transparent;
    }
    .status-hero.is-online {
      background: linear-gradient(135deg, #ecfdf5 0%, #ffffff 100%);
      border-color: #a7f3d0;
    }
    .status-hero.is-offline {
      background: linear-gradient(135deg, #fef2f2 0%, #ffffff 100%);
      border-color: #fecaca;
    }
    .status-indicator-dot {
      width: 11px;
      height: 11px;
      border-radius: 50%;
      display: inline-block;
    }
    .status-indicator-dot.online {
      background: #10b981;
      box-shadow: 0 0 0 4px rgba(16, 185, 129, 0.2);
    }
    .status-indicator-dot.offline {
      background: #ef4444;
      box-shadow: 0 0 0 4px rgba(239, 68, 68, 0.2);
    }
    .preview-box {
      background: linear-gradient(135deg, #06281e 0%, #0d4a36 100%);
      border-radius: 14px;
      padding: 24px;
      color: #ffffff;
    }
  </style>
</head>
<body>

<?php if (!$isUnlocked): ?>
  <!-- PASSWORD GATE VIEW -->
  <div class="d-flex align-items-center justify-content-center min-vh-100 p-3">
    <div class="gate-card">
      <div class="text-center mb-4">
        <div class="d-inline-flex align-items-center justify-content-center rounded-4 mb-3" style="width: 64px; height: 64px; background: #ecfdf5; border: 1px solid #a7f3d0; color: #059669;">
          <i class="fa-solid fa-shield-halved fs-3"></i>
        </div>
        <h4 class="fw-bold mb-1">Admin Site Control</h4>
        <p class="text-muted small mb-0">Enter the admin protected password to access website ON / OFF controls.</p>
      </div>

      <?php if (!empty($errorMsg)): ?>
        <div class="alert alert-danger py-2 px-3 small rounded-3 mb-3">
          <i class="fa-solid fa-circle-exclamation me-1"></i> <?= htmlspecialchars($errorMsg) ?>
        </div>
      <?php elseif (!empty($successMsg)): ?>
        <div class="alert alert-success py-2 px-3 small rounded-3 mb-3">
          <i class="fa-solid fa-circle-check me-1"></i> <?= htmlspecialchars($successMsg) ?>
        </div>
      <?php endif; ?>

      <form method="POST" action="" autocomplete="off">
        <input type="hidden" name="csrf_token" value="<?= htmlspecialchars($csrfToken) ?>">
        <input type="hidden" name="maint_action" value="unlock">

        <div class="mb-3">
          <label for="adminProtectedPassword" class="form-label small fw-semibold text-secondary">
            Admin Protected Password
          </label>
          <div class="input-group">
            <span class="input-group-text bg-light border-end-0 text-muted">
              <i class="fa-solid fa-key"></i>
            </span>
            <input type="password" id="adminProtectedPassword" name="admin_password" class="form-control border-start-0 border-end-0 py-2" placeholder="Enter protected password" required autofocus>
            <button type="button" class="btn btn-light border border-start-0 text-muted" onclick="togglePw('adminProtectedPassword', this)" aria-label="Show or hide password">
              <i class="fa-regular fa-eye"></i>
            </button>
          </div>
          <div class="form-text small text-muted mt-1">
            <?= $hasCustomPass ? 'Protected with custom maintenance password.' : 'Uses your authorized admin password.' ?>
          </div>
        </div>

        <button type="submit" class="btn btn-success w-100 rounded-pill py-2 fw-semibold shadow-sm" <?= ($_SESSION['maint_lockout_until'] > time()) ? 'disabled' : '' ?>>
          <i class="fa-solid fa-unlock-keyhole me-2"></i>Unlock Control Panel
        </button>
      </form>

      <div class="text-center mt-4 pt-3 border-top">
        <span class="badge rounded-pill <?= $isSiteOffline ? 'bg-danger bg-opacity-10 text-danger border border-danger border-opacity-25' : 'bg-success bg-opacity-10 text-success border border-success border-opacity-25' ?> px-3 py-2">
          <span class="status-indicator-dot <?= $isSiteOffline ? 'offline' : 'online' ?> me-1"></span>
          Current Website Status: <?= $isSiteOffline ? 'OFF (Downtime Active)' : 'ON (Live)' ?>
        </span>
      </div>
    </div>
  </div>

<?php else: ?>
  <!-- AUTHENTICATED CONTROL DASHBOARD -->
  <div class="control-shell">

    <!-- Top Bar -->
    <div class="d-flex align-items-center justify-content-between flex-wrap gap-3 mb-4">
      <div class="d-flex align-items-center gap-3">
        <img src="../favicon.png" alt="Eco Divine" class="rounded-3 border bg-white p-1 shadow-sm" style="width: 46px; height: 46px; object-fit: contain;">
        <div>
          <h4 class="fw-bold mb-0">Website Power &amp; Downtime Control</h4>
          <div class="small text-muted">
            Authenticated as <strong class="text-dark"><?= htmlspecialchars($_SESSION['eco_maint_actor'] ?? 'Administrator') ?></strong>
            &bull; Direct URL Access Only
          </div>
        </div>
      </div>

      <div class="d-flex align-items-center gap-2">
        <a href="dashboard.php" class="btn btn-sm btn-outline-secondary rounded-pill px-3">
          <i class="fa-solid fa-gauge-high me-1"></i> Admin Dashboard
        </a>
        <a href="?action=lock" class="btn btn-sm btn-outline-danger rounded-pill px-3">
          <i class="fa-solid fa-lock me-1"></i> Lock Page
        </a>
      </div>
    </div>

    <?php if (!empty($errorMsg)): ?>
      <div class="alert alert-danger alert-dismissible fade show rounded-4 shadow-sm mb-4" role="alert">
        <i class="fa-solid fa-triangle-exclamation me-2"></i> <?= htmlspecialchars($errorMsg) ?>
        <button type="button" class="btn-close" data-bs-dismiss="alert" aria-label="Close"></button>
      </div>
    <?php elseif (!empty($successMsg)): ?>
      <div class="alert alert-success alert-dismissible fade show rounded-4 shadow-sm mb-4" role="alert">
        <i class="fa-solid fa-circle-check me-2"></i> <?= htmlspecialchars($successMsg) ?>
        <button type="button" class="btn-close" data-bs-dismiss="alert" aria-label="Close"></button>
      </div>
    <?php endif; ?>

    <!-- Main Status & One-Click ON/OFF Card -->
    <div class="status-hero <?= $isSiteOffline ? 'is-offline' : 'is-online' ?> shadow-sm mb-4">
      <div class="row align-items-center g-4">
        <div class="col-lg-7">
          <div class="d-inline-flex align-items-center gap-2 px-3 py-1 rounded-pill bg-white border shadow-sm mb-3">
            <span class="status-indicator-dot <?= $isSiteOffline ? 'offline' : 'online' ?>"></span>
            <span class="small fw-bold text-uppercase <?= $isSiteOffline ? 'text-danger' : 'text-success' ?>">
              <?= $isSiteOffline ? 'Website is Currently OFF (Downtime)' : 'Website is Currently ON (Live)' ?>
            </span>
          </div>

          <h3 class="fw-bold mb-2">
            <?= $isSiteOffline ? 'Public Site &amp; Login Are Blocked' : 'All Public Pages &amp; Login Are Running Normally' ?>
          </h3>
          <p class="text-muted small mb-2">
            <?= $isSiteOffline
                ? 'Visitors opening public website pages or the login page currently see the HTTP 503 downtime notice.'
                : 'Turning the website OFF will immediately block all public pages and the login page with your downtime message.' ?>
          </p>
          <?php if (!empty($state['updated_at'])): ?>
            <div class="text-muted" style="font-size: 0.78rem;">
              <i class="fa-regular fa-clock me-1"></i>
              Last changed: <strong><?= htmlspecialchars($state['updated_at']) ?></strong>
              <?php if (!empty($state['updated_by'])): ?>
                by <strong><?= htmlspecialchars($state['updated_by']) ?></strong>
              <?php endif; ?>
            </div>
          <?php endif; ?>
        </div>

        <div class="col-lg-5 text-lg-end">
          <form method="POST" action="" id="toggleSiteForm">
            <input type="hidden" name="csrf_token" value="<?= htmlspecialchars($csrfToken) ?>">
            <input type="hidden" name="maint_action" value="set_site_status">
            <input type="hidden" name="target_status" value="<?= $isSiteOffline ? 'on' : 'off' ?>">
            <input type="hidden" name="downtime_message" id="hiddenDowntimeMsg" value="<?= htmlspecialchars($state['message']) ?>">

            <?php if ($isSiteOffline): ?>
              <button type="submit" class="btn btn-success btn-lg rounded-pill px-4 py-3 fw-bold shadow w-100 w-lg-auto">
                <i class="fa-solid fa-power-off me-2"></i>Turn Website ON (Go Live)
              </button>
            <?php else: ?>
              <button type="submit" class="btn btn-danger btn-lg rounded-pill px-4 py-3 fw-bold shadow w-100 w-lg-auto"
                      onclick="return confirm('Turn website OFF now? Public pages and login page will show the Downtime message.')">
                <i class="fa-solid fa-power-off me-2"></i>Turn Website OFF (Downtime)
              </button>
            <?php endif; ?>
          </form>
        </div>
      </div>
    </div>

    <div class="row g-4">
      <!-- Left: Message Configuration & Preview -->
      <div class="col-lg-7">
        <div class="panel-card p-4 h-100">
          <h5 class="fw-bold mb-1">
            <i class="fa-solid fa-message text-success me-2"></i>Downtime Display Message
          </h5>
          <p class="text-muted small mb-3">
            Shown to visitors on public pages and the login page whenever the website is OFF.
          </p>

          <form method="POST" action="" class="mb-4">
            <input type="hidden" name="csrf_token" value="<?= htmlspecialchars($csrfToken) ?>">
            <input type="hidden" name="maint_action" value="save_message_only">

            <div class="mb-2">
              <textarea name="downtime_message" id="downtimeMessageInput" rows="2" class="form-control" required oninput="syncPreviewText(this.value)"><?= htmlspecialchars($state['message']) ?></textarea>
            </div>
            <div class="d-flex justify-content-between align-items-center flex-wrap gap-2">
              <button type="button" class="btn btn-sm btn-link text-decoration-none px-0 text-muted" onclick="resetDefaultMessage()">
                <i class="fa-solid fa-rotate-left me-1"></i>Reset to default message
              </button>
              <button type="submit" class="btn btn-sm btn-dark rounded-pill px-3">
                <i class="fa-solid fa-floppy-disk me-1"></i>Save Message
              </button>
            </div>
          </form>

          <div class="small fw-semibold text-uppercase text-muted mb-2" style="letter-spacing: 0.06em;">
            Visitor Screen Preview
          </div>
          <div class="preview-box text-center">
            <div class="bg-white text-dark rounded-4 p-4 mx-auto" style="max-width: 440px;">
              <div class="d-inline-flex align-items-center gap-2 px-3 py-1 rounded-pill mb-2" style="background: #fffbeb; border: 1px solid #fde68a; color: #b45309; font-size: 11px; font-weight: 700;">
                <i class="fa-solid fa-server"></i> SERVER MAINTENANCE
              </div>
              <div class="fw-bold text-success text-uppercase mb-1" style="font-size: 11px; letter-spacing: 1.5px;">
                Eco Divine Beach Resort
              </div>
              <div class="fw-bold fs-6 text-dark mb-1" id="previewHeadline">
                <?= htmlspecialchars($state['message']) ?>
              </div>
              <div class="text-muted" style="font-size: 12px;">
                We are currently performing scheduled server updates to improve your experience.
              </div>
            </div>
          </div>
        </div>
      </div>

      <!-- Right: Scope & Protected Password Management -->
      <div class="col-lg-5 d-flex flex-column gap-4">
        <div class="panel-card p-4">
          <h6 class="fw-bold mb-3">
            <i class="fa-solid fa-route text-primary me-2"></i>Downtime Scope
          </h6>
          <div class="small mb-3">
            <div class="fw-semibold text-danger mb-1">
              <i class="fa-solid fa-ban me-1"></i>Blocked When OFF:
            </div>
            <ul class="text-muted ps-3 mb-0">
              <li>Public pages (<code>index.php</code>, <code>packages.php</code>, <code>details.php</code>, <code>resturant.php</code>)</li>
              <li>Public APIs (<code>fetch_cottages.php</code>, <code>handle_booking.php</code>, <code>mail.php</code>)</li>
              <li>Login pages (<code>login.php</code>, <code>admin/login.php</code>)</li>
            </ul>
          </div>
          <div class="small">
            <div class="fw-semibold text-success mb-1">
              <i class="fa-solid fa-circle-check me-1"></i>Always Accessible:
            </div>
            <ul class="text-muted ps-3 mb-0">
              <li>This URL-protected control page (<code>admin/maintenance.php</code>)</li>
              <li>Active logged-in admin sessions (<code>admin/dashboard.php</code>)</li>
            </ul>
          </div>
        </div>

        <div class="panel-card p-4">
          <h6 class="fw-bold mb-1">
            <i class="fa-solid fa-key text-warning me-2"></i>Protected Access Password
          </h6>
          <p class="text-muted small mb-3">
            Mode: <strong><?= $hasCustomPass ? 'Custom Maintenance Password' : 'Admin Account Password' ?></strong>
          </p>

          <form method="POST" action="" autocomplete="off">
            <input type="hidden" name="csrf_token" value="<?= htmlspecialchars($csrfToken) ?>">
            <input type="hidden" name="maint_action" value="update_protected_password">

            <div class="mb-2">
              <input type="password" name="current_password" class="form-control form-control-sm" placeholder="Current password" required>
            </div>
            <div class="mb-2">
              <input type="password" name="new_password" class="form-control form-control-sm" placeholder="New protected password (min 6 chars)" minlength="6" required>
            </div>
            <div class="mb-3">
              <input type="password" name="confirm_password" class="form-control form-control-sm" placeholder="Confirm new password" minlength="6" required>
            </div>
            <button type="submit" class="btn btn-sm btn-outline-success rounded-pill w-100 fw-semibold">
              <i class="fa-solid fa-shield-halved me-1"></i>Set Custom Protected Password
            </button>
          </form>

          <?php if ($hasCustomPass): ?>
            <form method="POST" action="" class="mt-2 pt-2 border-top" autocomplete="off">
              <input type="hidden" name="csrf_token" value="<?= htmlspecialchars($csrfToken) ?>">
              <input type="hidden" name="maint_action" value="reset_to_admin_password">
              <div class="input-group input-group-sm">
                <input type="password" name="current_password" class="form-control" placeholder="Current password to reset" required>
                <button type="submit" class="btn btn-outline-secondary">Use Admin Passwords</button>
              </div>
            </form>
          <?php endif; ?>
        </div>
      </div>
    </div>
  </div>
<?php endif; ?>

<script src="https://cdn.jsdelivr.net/npm/bootstrap@5.3.2/dist/js/bootstrap.bundle.min.js"></script>
<script>
function togglePw(inputId, btn) {
  const input = document.getElementById(inputId);
  if (!input) return;
  const isPass = input.type === 'password';
  input.type = isPass ? 'text' : 'password';
  const icon = btn.querySelector('i');
  if (icon) {
    icon.className = isPass ? 'fa-regular fa-eye-slash' : 'fa-regular fa-eye';
  }
}

function syncPreviewText(val) {
  const trimmed = (val || '').trim() || <?= json_encode(ECO_DEFAULT_DOWNTIME_MESSAGE) ?>;
  const headline = document.getElementById('previewHeadline');
  const hiddenInput = document.getElementById('hiddenDowntimeMsg');
  if (headline) headline.textContent = trimmed;
  if (hiddenInput) hiddenInput.value = val;
}

function resetDefaultMessage() {
  const def = <?= json_encode(ECO_DEFAULT_DOWNTIME_MESSAGE) ?>;
  const ta = document.getElementById('downtimeMessageInput');
  if (ta) {
    ta.value = def;
    syncPreviewText(def);
  }
}
</script>
</body>
</html>
