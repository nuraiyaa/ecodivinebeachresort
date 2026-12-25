<?php
// admin/includes/maintenance_helper.php
// Standalone site maintenance (downtime ON/OFF) state manager and guard.
// Intentionally requires zero database queries during public enforcement so public pages
// and the login page remain reliably blocked even during server or database maintenance.

if (!defined('ECO_MAINTENANCE_HELPER_LOADED')) {
    define('ECO_MAINTENANCE_HELPER_LOADED', true);
}

define('ECO_DEFAULT_DOWNTIME_MESSAGE', 'Downtime! server is in progress... please wait for the response.');

/**
 * Path to the runtime JSON state file (gitignored so live toggles never conflict with git pull).
 */
function getMaintenanceStateFilePath(): string
{
    return __DIR__ . '/maintenance_state.json';
}

/**
 * Default maintenance state structure.
 */
function getDefaultMaintenanceState(): array
{
    return [
        'enabled'       => false,
        'message'       => ECO_DEFAULT_DOWNTIME_MESSAGE,
        'updated_at'    => null,
        'updated_by'    => null,
        'cached_admins' => [],
    ];
}

/**
 * Load current maintenance state safely.
 */
function getMaintenanceState(): array
{
    $defaults = getDefaultMaintenanceState();
    $file = getMaintenanceStateFilePath();

    if (!is_file($file) || !is_readable($file)) {
        return $defaults;
    }

    $raw = @file_get_contents($file);
    if ($raw === false || trim($raw) === '') {
        return $defaults;
    }

    $decoded = json_decode($raw, true);
    if (!is_array($decoded)) {
        return $defaults;
    }

    $state = array_merge($defaults, $decoded);
    $state['enabled'] = !empty($state['enabled']);
    $msg = trim((string)($state['message'] ?? ''));
    $state['message'] = $msg !== '' ? $msg : ECO_DEFAULT_DOWNTIME_MESSAGE;

    if (!is_array($state['cached_admins'])) {
        $state['cached_admins'] = [];
    }

    return $state;
}

/**
 * Persist maintenance state atomically to disk.
 */
function saveMaintenanceState(array $state): bool
{
    $merged = array_merge(getDefaultMaintenanceState(), [
        'enabled'       => !empty($state['enabled']),
        'message'       => trim((string)($state['message'] ?? '')) ?: ECO_DEFAULT_DOWNTIME_MESSAGE,
        'updated_at'    => $state['updated_at'] ?? null,
        'updated_by'    => $state['updated_by'] ?? null,
        'cached_admins' => is_array($state['cached_admins'] ?? null) ? $state['cached_admins'] : [],
    ]);

    $json = json_encode($merged, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    if ($json === false) {
        return false;
    }

    $file = getMaintenanceStateFilePath();
    return @file_put_contents($file, $json . PHP_EOL, LOCK_EX) !== false;
}

/**
 * Cache hashed admin credentials into maintenance_state.json so a logged-out admin
 * can still sign in via /admin/maintenance.php even if MySQL is temporarily down.
 */
function syncCachedAdminsToMaintenanceState($conn): void
{
    if (!($conn instanceof mysqli)) {
        return;
    }

    try {
        $res = $conn->query("SELECT id, name, username, email, password, role FROM admins ORDER BY id ASC");
        if (!$res) {
            return;
        }

        $admins = [];
        while ($row = $res->fetch_assoc()) {
            if (!empty($row['password'])) {
                $admins[] = [
                    'id'       => (int)$row['id'],
                    'name'     => (string)($row['name'] ?? 'Admin'),
                    'username' => (string)($row['username'] ?? ''),
                    'email'    => (string)($row['email'] ?? ''),
                    'password' => (string)$row['password'],
                    'role'     => (string)($row['role'] ?? 'admin'),
                ];
            }
        }

        if (!empty($admins)) {
            $state = getMaintenanceState();
            $state['cached_admins'] = $admins;
            saveMaintenanceState($state);
        }
    } catch (Throwable $e) {
        // Non-fatal background sync
    }
}

/**
 * Returns true when public pages and login page should be blocked.
 */
function isSiteMaintenanceEnabled(): bool
{
    $state = getMaintenanceState();
    return !empty($state['enabled']);
}

/**
 * Output branded HTTP 503 Maintenance / Downtime response and terminate execution.
 */
function renderMaintenanceDowntimePage(?string $customMessage = null): void
{
    $state = getMaintenanceState();
    $message = trim((string)($customMessage ?? $state['message'] ?? ''));
    if ($message === '') {
        $message = ECO_DEFAULT_DOWNTIME_MESSAGE;
    }

    if (!headers_sent()) {
        http_response_code(503);
        header('Content-Type: text/html; charset=UTF-8');
        header('Retry-After: 300');
        header('Cache-Control: no-store, no-cache, must-revalidate, max-age=0');
        header('Pragma: no-cache');
        header('Expires: 0');
    }

    $safeMsg = htmlspecialchars($message, ENT_QUOTES, 'UTF-8');
    $year = date('Y');
    ?>
<!DOCTYPE html>
<html lang="en">
<head>
  <meta charset="UTF-8">
  <meta name="viewport" content="width=device-width, initial-scale=1.0">
  <meta name="robots" content="noindex, nofollow">
  <title>Downtime | Eco Divine Beach Resort</title>
  <style>
    :root {
      --bg-start: #06281e;
      --card-bg: #ffffff;
      --accent: #059669;
      --accent-soft: #ecfdf5;
      --accent-border: #a7f3d0;
      --warn-bg: #fffbeb;
      --warn-border: #fde68a;
      --text-dark: #0f172a;
      --text-muted: #475569;
    }
    * {
      box-sizing: border-box;
      margin: 0;
      padding: 0;
    }
    body {
      min-height: 100vh;
      font-family: -apple-system, BlinkMacSystemFont, "Segoe UI", Roboto, "Helvetica Neue", Arial, sans-serif;
      background: radial-gradient(circle at top right, #115e46 0%, var(--bg-start) 55%, #041d15 100%);
      color: var(--text-dark);
      display: flex;
      align-items: center;
      justify-content: center;
      padding: 24px;
    }
    .maintenance-card {
      width: 100%;
      max-width: 560px;
      background: var(--card-bg);
      border-radius: 24px;
      padding: 44px 36px 36px;
      text-align: center;
      box-shadow: 0 25px 60px rgba(0, 0, 0, 0.35);
      border: 1px solid rgba(255, 255, 255, 0.14);
    }
    .icon-badge {
      width: 76px;
      height: 76px;
      margin: 0 auto 22px;
      border-radius: 20px;
      background: var(--accent-soft);
      border: 1px solid var(--accent-border);
      display: flex;
      align-items: center;
      justify-content: center;
      color: var(--accent);
    }
    .status-pill {
      display: inline-flex;
      align-items: center;
      gap: 8px;
      padding: 6px 14px;
      border-radius: 999px;
      background: var(--warn-bg);
      border: 1px solid var(--warn-border);
      color: #b45309;
      font-size: 12px;
      font-weight: 700;
      letter-spacing: 0.08em;
      text-transform: uppercase;
      margin-bottom: 18px;
    }
    .pulse-dot {
      width: 8px;
      height: 8px;
      border-radius: 50%;
      background: #f59e0b;
      animation: pulseDot 1.6s infinite ease-in-out;
    }
    @keyframes pulseDot {
      0%, 100% { transform: scale(1); opacity: 1; }
      50% { transform: scale(1.45); opacity: 0.45; }
    }
    .brand-title {
      font-size: 13px;
      font-weight: 700;
      letter-spacing: 0.12em;
      text-transform: uppercase;
      color: var(--accent);
      margin-bottom: 10px;
    }
    h1 {
      font-size: 24px;
      line-height: 1.38;
      font-weight: 800;
      color: var(--text-dark);
      margin-bottom: 14px;
    }
    .sub-copy {
      font-size: 14.5px;
      line-height: 1.65;
      color: var(--text-muted);
      margin-bottom: 26px;
    }
    .action-row {
      display: flex;
      align-items: center;
      justify-content: center;
      gap: 12px;
      flex-wrap: wrap;
    }
    .btn-refresh {
      display: inline-flex;
      align-items: center;
      gap: 8px;
      background: var(--accent);
      color: #ffffff;
      border: none;
      border-radius: 999px;
      padding: 11px 24px;
      font-size: 14px;
      font-weight: 600;
      cursor: pointer;
      text-decoration: none;
      transition: background 0.2s ease, transform 0.15s ease;
    }
    .btn-refresh:hover {
      background: #047857;
      transform: translateY(-1px);
    }
    .divider {
      height: 1px;
      background: #e2e8f0;
      margin: 28px 0 18px;
    }
    .footer-meta {
      font-size: 12.5px;
      color: #64748b;
    }
    @media (max-width: 480px) {
      .maintenance-card { padding: 34px 22px 28px; border-radius: 18px; }
      h1 { font-size: 20px; }
    }
  </style>
</head>
<body>
  <main class="maintenance-card" role="main">
    <div class="icon-badge" aria-hidden="true">
      <svg width="38" height="38" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round">
        <rect x="2" y="3" width="20" height="8" rx="2"></rect>
        <rect x="2" y="13" width="20" height="8" rx="2"></rect>
        <line x1="6" y1="7" x2="6.01" y2="7"></line>
        <line x1="6" y1="17" x2="6.01" y2="17"></line>
      </svg>
    </div>

    <div class="status-pill">
      <span class="pulse-dot"></span>
      <span>Server Maintenance</span>
    </div>

    <div class="brand-title">Eco Divine Beach Resort</div>
    <h1><?= $safeMsg ?></h1>

    <p class="sub-copy">
      We are currently performing scheduled server updates to improve your experience. Access will be restored shortly.
    </p>

    <div class="action-row">
      <button type="button" class="btn-refresh" onclick="window.location.reload()">
        <svg width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.2" stroke-linecap="round" stroke-linejoin="round">
          <polyline points="23 4 23 10 17 10"></polyline>
          <path d="M20.49 15a9 9 0 1 1-2.12-9.36L23 10"></path>
        </svg>
        <span>Try Again</span>
      </button>
    </div>

    <div class="divider"></div>
    <div class="footer-meta">
      &copy; <?= $year ?> Eco Divine Beach Resort &bull; Saint Martin Island
    </div>
  </main>
</body>
</html>
    <?php
    exit;
}

/**
 * Enforce maintenance block if active. Intended ONLY for public pages and login page.
 */
function enforceMaintenanceIfActive(bool $isJsonEndpoint = false): void
{
    $state = getMaintenanceState();
    if (empty($state['enabled'])) {
        return;
    }

    $message = trim((string)($state['message'] ?? ''));
    if ($message === '') {
        $message = ECO_DEFAULT_DOWNTIME_MESSAGE;
    }

    if ($isJsonEndpoint) {
        if (!headers_sent()) {
            http_response_code(503);
            header('Content-Type: application/json; charset=UTF-8');
            header('Retry-After: 300');
            header('Cache-Control: no-store, no-cache, must-revalidate, max-age=0');
        }
        echo json_encode([
            'success'     => false,
            'maintenance' => true,
            'status'      => 'error',
            'error'       => $message,
            'message'     => $message,
        ]);
        exit;
    }

    renderMaintenanceDowntimePage($message);
}
