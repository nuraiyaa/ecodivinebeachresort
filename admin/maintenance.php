<?php
// admin/maintenance.php
// Secret URL-only Website ON/OFF (Downtime Mode) Control Page
// - If an admin is already logged in in the same browser ($_SESSION['admin_id']), grants immediate direct access.
// - If the admin is logged out (or session expired while the site is OFF), provides a secure admin sign-in gate
//   right on this page so the admin is NEVER locked out of either the maintenance page or admin/dashboard.php.

if (!ob_get_level()) {
    ob_start();
}

if (session_status() === PHP_SESSION_NONE) {
    session_start();
}

if (!headers_sent()) {
    header('X-Robots-Tag: noindex, nofollow');
    header('Cache-Control: no-store, no-cache, must-revalidate, max-age=0');
    header('Pragma: no-cache');
}

require_once __DIR__ . '/includes/maintenance_helper.php';
date_default_timezone_set('Asia/Dhaka');

// Connect using the exact same db.php used by login.php & dashboard.php, wrapped safely
// so maintenance.php still works via cached admin hashes if MySQL is temporarily down.
$conn = null;
try {
    mysqli_report(MYSQLI_REPORT_ERROR | MYSQLI_REPORT_STRICT);
    require_once __DIR__ . '/includes/db.php';
} catch (Throwable $e) {
    $conn = null;
}

if ($conn instanceof mysqli) {
    syncCachedAdminsToMaintenanceState($conn);
}

if (empty($_SESSION['maint_csrf_token'])) {
    $_SESSION['maint_csrf_token'] = bin2hex(random_bytes(32));
}
if (!isset($_SESSION['maint_login_attempts'])) {
    $_SESSION['maint_login_attempts'] = 0;
    $_SESSION['maint_lockout_until'] = 0;
}

/**
 * Authenticate an admin from live MySQL admins table, or cached_admins fallback when DB is offline.
 */
function authenticateAdminForMaintenance(string $identifier, string $password, $conn, array $state): ?array
{
    if ($identifier === '' || $password === '') {
        return null;
    }

    if ($conn instanceof mysqli) {
        try {
            $stmt = $conn->prepare("SELECT id, name, username, email, password, role FROM admins WHERE (username = ? OR email = ?) LIMIT 1");
            if ($stmt) {
                $stmt->bind_param("ss", $identifier, $identifier);
                $stmt->execute();
                $res = $stmt->get_result();
                $row = ($res && $res->num_rows === 1) ? $res->fetch_assoc() : null;
                $stmt->close();

                if ($row && password_verify($password, $row['password'])) {
                    return $row;
                }
            }
        } catch (Throwable $e) {
            // Fall through to cached fallback below
        }
    }

    foreach (($state['cached_admins'] ?? []) as $cached) {
        $matchId = strcasecmp((string)($cached['username'] ?? ''), $identifier) === 0
                || strcasecmp((string)($cached['email'] ?? ''), $identifier) === 0;
        if ($matchId && !empty($cached['password']) && password_verify($password, (string)$cached['password'])) {
            return $cached;
        }
    }

    return null;
}

$errorMsg   = '';
$successMsg = '';
$state      = getMaintenanceState();

if (($_SERVER['REQUEST_METHOD'] ?? 'GET') === 'POST') {
    $submittedCsrf = (string)($_POST['csrf_token'] ?? '');
    if (!hash_equals($_SESSION['maint_csrf_token'], $submittedCsrf)) {
        $errorMsg = 'Security validation failed. Please refresh the page and try again.';
    } else {
        $action = trim((string)($_POST['maint_action'] ?? ''));

        // A) Logged-out Admin Recovery Sign-In (restores full admin session + grants access)
        if ($action === 'admin_recovery_login') {
            if ($_SESSION['maint_lockout_until'] > time()) {
                $wait = $_SESSION['maint_lockout_until'] - time();
                $errorMsg = "Too many failed attempts. Please wait {$wait} seconds before trying again.";
            } else {
                $identifier = trim((string)($_POST['username_or_email'] ?? ''));
                $password   = trim((string)($_POST['password'] ?? ''));

                if ($identifier === '' || $password === '') {
                    $errorMsg = 'Please enter both admin username/email and password.';
                } else {
                    $matchedAdmin = authenticateAdminForMaintenance($identifier, $password, $conn, $state);
                    if ($matchedAdmin) {
                        session_regenerate_id(true);
                        $_SESSION['maint_login_attempts'] = 0;
                        $_SESSION['maint_lockout_until']  = 0;

                        $_SESSION['admin_id']       = (int)$matchedAdmin['id'];
                        $_SESSION['admin_name']     = $matchedAdmin['name'];
                        $_SESSION['admin_username'] = $matchedAdmin['username'];
                        $_SESSION['admin_email']    = $matchedAdmin['email'];
                        $_SESSION['admin_role']     = $matchedAdmin['role'] ?? 'admin';
                        $_SESSION['logged_in_at']   = time();
                        $_SESSION['last_activity']  = time();
                        $_SESSION['csrf_token']     = bin2hex(random_bytes(32));
                        $_SESSION['maint_csrf_token'] = bin2hex(random_bytes(32));

                        header('Location: maintenance.php');
                        exit;
                    }

                    $_SESSION['maint_login_attempts']++;
                    if ($_SESSION['maint_login_attempts'] >= 5) {
                        $_SESSION['maint_lockout_until'] = time() + 60;
                        $errorMsg = 'Too many incorrect attempts. Locked for 60 seconds.';
                    } else {
                        $left = 5 - $_SESSION['maint_login_attempts'];
                        $errorMsg = "Invalid admin username/email or password. ({$left} attempt(s) remaining)";
                    }
                }
            }
        }
        // B) Authenticated Controls (requires logged-in admin session)
        elseif (!empty($_SESSION['admin_id'])) {
            $adminName = trim((string)($_SESSION['admin_name'] ?? $_SESSION['admin_username'] ?? 'Admin'));

            if ($action === 'set_site_status') {
                $targetOffline = ($_POST['target_status'] ?? '') === 'off';
                $newMessage    = trim((string)($_POST['downtime_message'] ?? ''));
                if ($newMessage === '') {
                    $newMessage = ECO_DEFAULT_DOWNTIME_MESSAGE;
                }

                $state['enabled']    = $targetOffline;
                $state['message']    = $newMessage;
                $state['updated_at'] = date('Y-m-d H:i:s');
                $state['updated_by'] = $adminName;

                if (saveMaintenanceState($state)) {
                    $successMsg = $targetOffline
                        ? 'Website is now OFF (Downtime mode active). Public pages and the login page are blocked.'
                        : 'Website is now ON (Live). All public pages and login are operating normally.';
                } else {
                    $errorMsg = 'Failed to save maintenance state file. Please check write permissions on admin/includes/.';
                }
            } elseif ($action === 'save_message_only') {
                $newMessage = trim((string)($_POST['downtime_message'] ?? ''));
                if ($newMessage === '') {
                    $newMessage = ECO_DEFAULT_DOWNTIME_MESSAGE;
                }

                $state['message']    = $newMessage;
                $state['updated_at'] = date('Y-m-d H:i:s');
                $state['updated_by'] = $adminName;

                if (saveMaintenanceState($state)) {
                    $successMsg = 'Downtime message updated successfully.';
                } else {
                    $errorMsg = 'Could not save downtime message.';
                }
            }
        }
    }
}

$state           = getMaintenanceState();
$isLoggedInAdmin = !empty($_SESSION['admin_id']);
$isSiteOffline   = !empty($state['enabled']);
$adminName       = trim((string)($_SESSION['admin_name'] ?? $_SESSION['admin_username'] ?? 'Admin'));
$csrfToken       = $_SESSION['maint_csrf_token'];
?>
<!DOCTYPE html>
<html lang="en">
<head>
  <meta charset="utf-8">
  <meta name="viewport" content="width=device-width, initial-scale=1">
  <meta name="robots" content="noindex, nofollow">
  <title>Site Control &bull; Eco Divine Beach Resort</title>
  <link rel="icon" href="../favicon.png">
  <link rel="preconnect" href="https://fonts.googleapis.com">
  <link rel="preconnect" href="https://fonts.gstatic.com" crossorigin>
  <link href="https://fonts.googleapis.com/css2?family=Poppins:wght@300;400;500;600;700;800&display=swap" rel="stylesheet">
  <link href="https://cdn.jsdelivr.net/npm/bootstrap@5.3.2/dist/css/bootstrap.min.css" rel="stylesheet">
  <link href="https://cdnjs.cloudflare.com/ajax/libs/font-awesome/6.5.0/css/all.min.css" rel="stylesheet">
  <style>
    :root {
      --primary: #059669;
      --border-soft: #e2e8f0;
      --text-dark: #0f172a;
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

<?php if (!$isLoggedInAdmin): ?>
  <!-- LOGGED-OUT ADMIN SIGN-IN GATE (PREVENTS LOCKOUT EVEN WHEN login.php IS BLOCKED) -->
  <div class="d-flex align-items-center justify-content-center min-vh-100 p-3">
    <div class="gate-card">
      <div class="text-center mb-4">
        <div class="d-inline-flex align-items-center justify-content-center rounded-4 mb-3" style="width: 64px; height: 64px; background: #ecfdf5; border: 1px solid #a7f3d0; color: #059669;">
          <i class="fa-solid fa-user-shield fs-3"></i>
        </div>
        <h4 class="fw-bold mb-1">Admin Verification Required</h4>
        <p class="text-muted small mb-0">
          Your browser is not signed in as an admin. Sign in with your admin account to manage site status and access the dashboard.
        </p>
      </div>

      <?php if (!empty($errorMsg)): ?>
        <div class="alert alert-danger py-2 px-3 small rounded-3 mb-3">
          <i class="fa-solid fa-circle-exclamation me-1"></i> <?= htmlspecialchars($errorMsg) ?>
        </div>
      <?php endif; ?>

      <form method="POST" action="" autocomplete="on">
        <input type="hidden" name="csrf_token" value="<?= htmlspecialchars($csrfToken) ?>">
        <input type="hidden" name="maint_action" value="admin_recovery_login">

        <div class="mb-3">
          <label for="maintUserInput" class="form-label small fw-semibold text-secondary">Username or Email</label>
          <div class="input-group">
            <span class="input-group-text bg-light border-end-0 text-muted"><i class="fa-solid fa-user"></i></span>
            <input type="text" id="maintUserInput" name="username_or_email" class="form-control border-start-0 py-2" placeholder="Admin username or email" required autofocus>
          </div>
        </div>

        <div class="mb-4">
          <label for="maintPassInput" class="form-label small fw-semibold text-secondary">Admin Password</label>
          <div class="input-group">
            <span class="input-group-text bg-light border-end-0 text-muted"><i class="fa-solid fa-lock"></i></span>
            <input type="password" id="maintPassInput" name="password" class="form-control border-start-0 border-end-0 py-2" placeholder="Enter admin password" required>
            <button type="button" class="btn btn-light border border-start-0 text-muted" onclick="togglePw('maintPassInput', this)" aria-label="Show or hide password">
              <i class="fa-regular fa-eye"></i>
            </button>
          </div>
        </div>

        <button type="submit" class="btn btn-success w-100 rounded-pill py-2 fw-semibold shadow-sm" <?= ($_SESSION['maint_lockout_until'] > time()) ? 'disabled' : '' ?>>
          <i class="fa-solid fa-right-to-bracket me-2"></i>Sign In &amp; Open Control Panel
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
  <!-- AUTHENTICATED ADMIN CONTROL DASHBOARD -->
  <div class="control-shell">

    <!-- Top Bar -->
    <div class="d-flex align-items-center justify-content-between flex-wrap gap-3 mb-4">
      <div class="d-flex align-items-center gap-3">
        <img src="../favicon.png" alt="Eco Divine" class="rounded-3 border bg-white p-1 shadow-sm" style="width: 46px; height: 46px; object-fit: contain;">
        <div>
          <h4 class="fw-bold mb-0">Website Power &amp; Downtime Control</h4>
          <div class="small text-muted">
            Signed in as <strong class="text-dark"><?= htmlspecialchars($adminName) ?></strong>
            &bull; Direct URL Access Only
          </div>
        </div>
      </div>

      <div class="d-flex align-items-center gap-2">
        <a href="dashboard.php" class="btn btn-sm btn-outline-secondary rounded-pill px-3">
          <i class="fa-solid fa-gauge-high me-1"></i> Admin Dashboard
        </a>
        <a href="logout.php" class="btn btn-sm btn-outline-danger rounded-pill px-3"
           <?= $isSiteOffline ? 'onclick="return confirm(\'Website is currently OFF, so normal admin/login.php is blocked. You can still sign back in via admin/maintenance.php. Continue signing out?\')"' : '' ?>>
          <i class="fa-solid fa-right-from-bracket me-1"></i> Sign Out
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

      <!-- Right: Scope Card -->
      <div class="col-lg-5">
        <div class="panel-card p-4 h-100">
          <h6 class="fw-bold mb-3">
            <i class="fa-solid fa-route text-primary me-2"></i>Downtime Scope &amp; Lockout Protection
          </h6>
          <div class="small mb-3">
            <div class="fw-semibold text-danger mb-1">
              <i class="fa-solid fa-ban me-1"></i>Blocked When OFF:
            </div>
            <ul class="text-muted ps-3 mb-0">
              <li>Public pages (<code>index.php</code>, <code>packages.php</code>, <code>details.php</code>, <code>resturant.php</code>)</li>
              <li>Public APIs (<code>fetch_cottages.php</code>, <code>handle_booking.php</code>, <code>mail.php</code>)</li>
              <li>Public Login pages (<code>login.php</code>, <code>admin/login.php</code>)</li>
            </ul>
          </div>
          <div class="small mb-3">
            <div class="fw-semibold text-success mb-1">
              <i class="fa-solid fa-circle-check me-1"></i>Lockout Prevention:
            </div>
            <ul class="text-muted ps-3 mb-0">
              <li>Same-browser logged-in admins open <code>admin/maintenance.php</code> directly without re-entering credentials.</li>
              <li>If signed out while the site is OFF, admins can sign back in right from <code>admin/maintenance.php</code> to restore both site control and dashboard access.</li>
            </ul>
          </div>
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
