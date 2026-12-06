<?php
// admin/includes/bookings_helper.php
// Server-side query, search, status filtering, pagination, and HTML row renderer for Bookings Management

if (!defined('ECO_BOOKINGS_HELPER_LOADED')) {
    define('ECO_BOOKINGS_HELPER_LOADED', true);
}

/**
 * Fetch global status counts for Bookings Management filter pills.
 */
function getBookingStatusCounts($conn) {
    return [
        'all'       => (int)($conn->query("SELECT COUNT(*) as c FROM bookings")->fetch_assoc()['c'] ?? 0),
        'pending'   => (int)($conn->query("SELECT COUNT(*) as c FROM bookings WHERE status='pending'")->fetch_assoc()['c'] ?? 0),
        'accepted'  => (int)($conn->query("SELECT COUNT(*) as c FROM bookings WHERE status='accepted'")->fetch_assoc()['c'] ?? 0),
        'cancelled' => (int)($conn->query("SELECT COUNT(*) as c FROM bookings WHERE status='cancelled'")->fetch_assoc()['c'] ?? 0),
        'refunded'  => (int)($conn->query("SELECT COUNT(*) as c FROM bookings WHERE status='cancelled' AND (refund_amount > 0 OR cancellation_fee > 0)")->fetch_assoc()['c'] ?? 0),
    ];
}

/**
 * Fetch filtered, searched, and paginated bookings directly from MySQL (no arbitrary 200-row cap).
 */
function fetchFilteredBookingsPage($conn, $filter = 'all', $search = '', $page = 1, $perPage = 100) {
    $filter  = in_array($filter, ['all', 'pending', 'accepted', 'cancelled', 'refunded'], true) ? $filter : 'all';
    $search  = trim((string)$search);
    $perPage = max(10, min(200, intval($perPage)));
    $page    = max(1, intval($page));

    $where = [];

    if ($filter === 'pending') {
        $where[] = "b.status = 'pending'";
    } elseif ($filter === 'accepted') {
        $where[] = "b.status = 'accepted'";
    } elseif ($filter === 'cancelled') {
        $where[] = "b.status = 'cancelled'";
    } elseif ($filter === 'refunded') {
        $where[] = "b.status = 'cancelled' AND (b.refund_amount > 0 OR b.cancellation_fee > 0)";
    }

    if ($search !== '') {
        $esc = $conn->real_escape_string($search);
        $cleanDigits = preg_replace('/[^0-9]/', '', $search);
        $searchOr = [
            "b.customer_name LIKE '%$esc%'",
            "b.customer_phone LIKE '%$esc%'",
            "b.customer_email LIKE '%$esc%'",
            "b.check_in LIKE '%$esc%'",
            "b.check_out LIKE '%$esc%'",
            "b.notes LIKE '%$esc%'",
            "c.title LIKE '%$esc%'",
            "EXISTS (SELECT 1 FROM booking_cottages bc_s JOIN cottages c_s ON bc_s.cottage_id = c_s.id WHERE bc_s.booking_id = b.id AND c_s.title LIKE '%$esc%')"
        ];

        if ($cleanDigits !== '') {
            $digEsc = $conn->real_escape_string($cleanDigits);
            $searchOr[] = "REPLACE(REPLACE(REPLACE(COALESCE(b.customer_phone, ''), '-', ''), ' ', ''), '+', '') LIKE '%$digEsc%'";
        }

        if (preg_match('/^(?:#|eco)?0*(\d+)$/i', $search, $m)) {
            $idNum = intval($m[1]);
            if ($idNum > 0) {
                $searchOr[] = "b.id = $idNum";
            }
        }

        $where[] = '(' . implode(' OR ', $searchOr) . ')';
    }

    $whereSql = !empty($where) ? ('WHERE ' . implode(' AND ', $where)) : '';

    $countSql = "
        SELECT COUNT(*) as total
        FROM bookings b
        LEFT JOIN cottages c ON b.cottage_id = c.id
        $whereSql
    ";
    $totalRows = (int)($conn->query($countSql)->fetch_assoc()['total'] ?? 0);
    $totalPages = max(1, (int)ceil($totalRows / $perPage));
    if ($page > $totalPages) {
        $page = $totalPages;
    }
    $offset = ($page - 1) * $perPage;

    $dataSql = "
        SELECT b.*, 
               COALESCE(
                   (SELECT GROUP_CONCAT(c2.title ORDER BY c2.title SEPARATOR ', ')
                    FROM booking_cottages bc2 
                    JOIN cottages c2 ON bc2.cottage_id = c2.id 
                    WHERE bc2.booking_id = b.id),
                   c.title,
                   'Resort Cottage'
               ) AS cottage_title,
               COALESCE(
                   NULLIF(
                       (SELECT COUNT(DISTINCT bc3.cottage_id)
                        FROM booking_cottages bc3 
                        WHERE bc3.booking_id = b.id),
                       0
                   ),
                   1
               ) AS cottage_count,
               c.price AS cottage_price, 
               c.weekend_price, 
               c.is_weekend, 
               a.name AS accepted_by_name 
        FROM bookings b 
        LEFT JOIN cottages c ON b.cottage_id = c.id 
        LEFT JOIN admins a ON b.accepted_by = a.id 
        $whereSql
        ORDER BY b.id DESC 
        LIMIT $perPage OFFSET $offset
    ";

    $rows = [];
    $res = $conn->query($dataSql);
    if ($res) {
        while ($row = $res->fetch_assoc()) {
            $rows[] = $row;
        }
    }

    return [
        'rows'        => $rows,
        'total_rows'  => $totalRows,
        'page'        => $page,
        'per_page'    => $perPage,
        'total_pages' => $totalPages,
        'offset'      => $offset,
        'filter'      => $filter,
        'search'      => $search,
    ];
}

/**
 * Render the <tbody> rows HTML for Bookings Management table.
 */
function renderBookingsTableBodyHtml($bookingsList, $hasFilterOrSearch = false) {
    ob_start();
    if (empty($bookingsList)) {
        ?>
        <tr>
          <td colspan="7" class="text-center py-5 text-muted">
            <?php if ($hasFilterOrSearch): ?>
              No bookings matched your current search or status filter.
            <?php else: ?>
              No bookings found. Use "Make Booking for Guest" to create a new reservation!
            <?php endif; ?>
          </td>
        </tr>
        <?php
    } else {
        foreach ($bookingsList as $b) {
            $status = $b['status'];
            $statusClass = ($status === 'accepted') ? 'status-badge-accepted' : (($status === 'cancelled') ? 'status-badge-cancelled' : 'status-badge-pending');
            $statusLabel = ($status === 'accepted') ? 'Confirmed' : ucfirst($status);

            // Calculate nights safely with fallbacks
            $cinStr = (!empty($b['check_in']) && $b['check_in'] !== '0000-00-00') ? $b['check_in'] : date('Y-m-d');
            $coutStr = (!empty($b['check_out']) && $b['check_out'] !== '0000-00-00') ? $b['check_out'] : date('Y-m-d', strtotime($cinStr . ' +1 day'));

            try {
                $cin = new DateTime($cinStr);
                $cout = new DateTime($coutStr);
                if ($cout > $cin) {
                    $diff = $cin->diff($cout)->days;
                    $nights = max(1, $diff);
                } else {
                    $nights = 1;
                    $coutStr = date('Y-m-d', strtotime($cinStr . ' +1 day'));
                }
            } catch (Exception $e) {
                $nights = 1;
                $coutStr = date('Y-m-d', strtotime($cinStr . ' +1 day'));
            }

            // Nightly price based on weekend rate if active
            $effectiveRate = ((int)($b['is_weekend'] ?? 0) === 1 && !empty($b['weekend_price'])) ? floatval($b['weekend_price']) : floatval($b['cottage_price'] ?? 0);

            // Total calculation: if total_amount > 0 in database use it, else nights * effectiveRate
            $dbTotal = floatval($b['total_amount'] ?? 0);
            $calcTotal = ($dbTotal > 0) ? $dbTotal : ($effectiveRate * $nights);

            $adv = floatval($b['advance_amount'] ?? 0);
            $disc = floatval($b['discount_amount'] ?? 0);

            // Due calculation
            if (isset($b['due_amount']) && floatval($b['due_amount']) > 0) {
                $due = floatval($b['due_amount']);
            } else {
                $due = max(0, $calcTotal - $adv - $disc);
            }

            $refAmt = floatval($b['refund_amount'] ?? 0);
            $cancFee = floatval($b['cancellation_fee'] ?? 0);
            $isRefunded = ($refAmt > 0 || $cancFee > 0);

            $modalPayload = [
              'id' => (int)$b['id'],
              'customer_name' => $b['customer_name'] ?? '',
              'customer_phone' => $b['customer_phone'] ?? '',
              'customer_email' => $b['customer_email'] ?? '',
              'cottage_title' => $b['cottage_title'] ?? 'Resort Cottage',
              'cottage_count' => (int)($b['cottage_count'] ?? 1),
              'check_in' => $cinStr,
              'check_out' => $coutStr,
              'nights' => $nights,
              'effective_rate' => $effectiveRate,
              'calculated_total' => $calcTotal,
              'advance_amount' => $adv,
              'discount_amount' => $disc,
              'due_amount' => $due,
              'payment_method' => $b['payment_method'] ?? 'bKash (Personal / Merchant)',
              'notes' => $b['notes'] ?? '',
              'status' => $status
            ];

            $cancelPayload = [
              'id' => (int)$b['id'],
              'b_code' => 'ECO' . str_pad($b['id'], 4, '0', STR_PAD_LEFT),
              'customer_name' => $b['customer_name'] ?? 'Guest',
              'customer_phone' => $b['customer_phone'] ?? '',
              'customer_email' => $b['customer_email'] ?? '',
              'cottage_title' => $b['cottage_title'] ?? 'Resort Cottage',
              'cottage_count' => (int)($b['cottage_count'] ?? 1),
              'check_in' => $cinStr,
              'check_out' => $coutStr,
              'nights' => $nights,
              'effective_rate' => $effectiveRate,
              'calculated_total' => $calcTotal,
              'advance_amount' => $adv,
              'discount_amount' => $disc,
              'due_amount' => $due,
              'payment_method' => $b['payment_method'] ?? 'bKash (Personal / Merchant)',
              'status' => $status,
              'refund_amount' => $refAmt,
              'cancellation_fee' => $cancFee,
              'refund_method' => $b['refund_method'] ?? 'bKash (Personal / Merchant)',
              'refund_trx_id' => $b['refund_trx_id'] ?? ''
            ];
            ?>
            <tr class="booking-row" id="booking-row-<?= $b['id'] ?>" data-status="<?= htmlspecialchars($status) ?>" data-refunded="<?= $isRefunded ? '1' : '0' ?>" data-booking-json='<?= json_encode($cancelPayload, JSON_HEX_APOS | JSON_HEX_QUOT) ?>'>
              <td><strong>#<?= $b['id'] ?></strong></td>
              <td>
                <div class="fw-bold text-dark"><?= htmlspecialchars($b['cottage_title'] ?? 'Resort Cottage') ?></div>
                <?php if (($b['cottage_count'] ?? 1) > 1): ?>
                  <span class="badge bg-primary bg-opacity-10 text-primary border border-primary border-opacity-25" style="font-size:0.72rem;">
                    <i class="fa-solid fa-hotel me-1"></i><?= $b['cottage_count'] ?> Cottages
                  </span>
                <?php endif; ?>
                <small class="text-muted"><i class="fa-solid fa-tag me-1"></i>৳ <?= number_format($effectiveRate) ?>/night</small>
              </td>
              <td>
                <div class="fw-bold text-dark"><?= htmlspecialchars($b['customer_name']) ?></div>
                <div><a href="tel:<?= htmlspecialchars($b['customer_phone']) ?>" class="text-success fw-medium text-decoration-none"><i class="fa-solid fa-phone me-1"></i><?= htmlspecialchars($b['customer_phone']) ?></a></div>
                <?php if(!empty($b['customer_email'])): ?>
                  <small class="text-muted"><i class="fa-solid fa-envelope me-1"></i><?= htmlspecialchars($b['customer_email']) ?></small>
                <?php endif; ?>
              </td>
              <td>
                <div class="small mb-1">
                  <span class="text-success fw-semibold"><i class="fa-solid fa-calendar-check me-1"></i><?= htmlspecialchars($cinStr) ?></span> &rarr;
                  <span class="text-danger fw-semibold"><i class="fa-solid fa-calendar-xmark me-1"></i><?= htmlspecialchars($coutStr) ?></span>
                </div>
                <span class="badge bg-light text-muted border"><?= $nights ?> Night<?= ($nights > 1 ? 's' : '') ?></span>
              </td>
              <td>
                <?php if ($status === 'cancelled'): ?>
                  <div class="text-danger fw-semibold" style="font-size: 0.88rem;"><i class="fa-solid fa-ban me-1"></i>Cancelled</div>
                  <?php if($refAmt > 0): ?>
                    <div class="small text-info fw-semibold mt-1">
                      <i class="fa-solid fa-arrow-rotate-left me-1"></i>Refunded: ৳ <?= number_format($refAmt, 2) ?>
                    </div>
                  <?php endif; ?>
                  <?php if($cancFee > 0): ?>
                    <div class="small text-muted" style="font-size: 0.72rem;">
                      <i class="fa-solid fa-receipt me-1"></i>Fee Retained: ৳ <?= number_format($cancFee, 2) ?>
                    </div>
                  <?php endif; ?>
                  <?php if(!empty($b['refund_method'])): ?>
                    <div class="mt-1">
                      <span class="badge bg-light text-secondary border" style="font-size: 0.68rem;">
                        <i class="fa-solid fa-wallet me-1 text-info"></i><?= htmlspecialchars($b['refund_method']) ?>
                        <?= !empty($b['refund_trx_id']) ? ' (' . htmlspecialchars($b['refund_trx_id']) . ')' : '' ?>
                      </span>
                    </div>
                  <?php endif; ?>
                <?php else: ?>
                  <div class="text-dark fw-bold" style="font-size: 0.95rem;">৳ <?= number_format($calcTotal, 2) ?></div>
                  <div class="small">
                    <span class="text-success fw-semibold"><i class="fa-solid fa-arrow-down me-1"></i>Collected: ৳ <?= number_format($adv, 2) ?></span>
                  </div>
                  <?php if($due > 0): ?>
                    <div class="small mt-1">
                      <span class="fw-bold" style="color: #d97706 !important;"><i class="fa-solid fa-clock me-1"></i>Due: ৳ <?= number_format($due, 2) ?></span>
                    </div>
                  <?php elseif($calcTotal > 0): ?>
                    <div class="mt-1">
                      <span class="badge bg-success bg-opacity-10 text-success border border-success border-opacity-25 py-0 px-2 fw-semibold" style="font-size: 0.72rem;">
                        <i class="fa-solid fa-circle-check me-1"></i>Paid in Full
                      </span>
                    </div>
                  <?php endif; ?>
                  <?php if($disc > 0): ?>
                    <div class="text-muted small mt-1" style="font-size: 0.72rem;">
                      <i class="fa-solid fa-tag me-1 text-danger"></i>Disc: ৳ <?= number_format($disc, 2) ?>
                    </div>
                  <?php endif; ?>
                  <?php if(!empty($b['payment_method'])): ?>
                    <div class="mt-1">
                      <span class="badge bg-light text-secondary border" style="font-size: 0.7rem;">
                        <i class="fa-solid fa-wallet me-1 text-muted"></i><?= htmlspecialchars($b['payment_method']) ?>
                      </span>
                    </div>
                  <?php endif; ?>
                <?php endif; ?>
                <?php if(!empty($b['notes'])): ?>
                  <div class="text-muted mt-1 text-truncate" style="font-size: 0.7rem; max-width: 175px;" title="<?= htmlspecialchars($b['notes']) ?>">
                    <i class="fa-solid fa-note-sticky text-warning me-1"></i><?= htmlspecialchars($b['notes']) ?>
                  </div>
                <?php endif; ?>
              </td>
              <td>
                <span class="status-badge <?= $statusClass ?> mb-1">
                  <?= $statusLabel ?>
                </span>
                <?php if($status === 'cancelled' && $isRefunded): ?>
                  <div>
                    <span class="badge bg-info bg-opacity-10 text-info border border-info border-opacity-25 py-0 px-2 fw-semibold" style="font-size: 0.72rem;">
                      <i class="fa-solid fa-rotate-left me-1"></i>Refunded
                    </span>
                  </div>
                <?php endif; ?>
                <?php if(!empty($b['accepted_by_name'])): ?>
                  <div class="text-muted" style="font-size: 0.72rem;">
                    <i class="fa-solid fa-user-check me-1"></i>By: <?= htmlspecialchars($b['accepted_by_name']) ?>
                  </div>
                <?php endif; ?>
              </td>
              <td>
                <div class="d-flex align-items-center gap-1 flex-wrap">
                  <?php if($status === 'pending'): ?>
                    <button type="button" class="btn btn-sm btn-success rounded-pill px-3 py-1 shadow-sm fw-semibold" onclick='openConfirmModal(<?= json_encode($modalPayload, JSON_HEX_APOS | JSON_HEX_QUOT) ?>)'>
                      <i class="fa-solid fa-check me-1"></i> Confirm
                    </button>
                    <button type="button" class="btn btn-sm btn-outline-danger rounded-pill px-2 py-1 shadow-sm fw-semibold" title="Cancel Booking & Refund" onclick='openCancelRefundModal(<?= json_encode($cancelPayload, JSON_HEX_APOS | JSON_HEX_QUOT) ?>)'>
                      <i class="fa-solid fa-ban me-1"></i> Cancel
                    </button>
                  <?php elseif($status === 'accepted'): ?>
                    <span class="text-success small fw-semibold me-1"><i class="fa-solid fa-circle-check"></i> Confirmed</span>
                    <?php if ($due <= 0 && $calcTotal > 0): ?>
                      <a href="invoice.php?booking_id=<?= $b['id'] ?>" target="_blank" class="btn btn-sm btn-outline-success rounded-pill px-2 py-1 shadow-sm fw-semibold d-inline-flex align-items-center gap-1" title="Download Official Invoice Receipt">
                        <i class="fa-solid fa-file-invoice-dollar"></i>
                        <span>Invoice</span>
                      </a>
                    <?php endif; ?>
                    <button type="button" class="btn btn-sm btn-outline-success rounded-pill px-2 py-1" title="Payment Details / Update" onclick='openConfirmModal(<?= json_encode($modalPayload, JSON_HEX_APOS | JSON_HEX_QUOT) ?>)'>
                      <i class="fa-solid fa-file-invoice-dollar me-1"></i> Payment
                    </button>
                    <button type="button" class="btn btn-sm btn-outline-danger rounded-pill px-2 py-1 shadow-sm fw-semibold" title="Cancel & Refund Booking" onclick='openCancelRefundModal(<?= json_encode($cancelPayload, JSON_HEX_APOS | JSON_HEX_QUOT) ?>)'>
                      <i class="fa-solid fa-ban me-1"></i> Cancel / Refund
                    </button>
                  <?php elseif($status === 'cancelled'): ?>
                    <button type="button" class="btn btn-sm btn-outline-secondary rounded-pill px-2 py-1" title="Re-confirm Booking" onclick='openConfirmModal(<?= json_encode($modalPayload, JSON_HEX_APOS | JSON_HEX_QUOT) ?>)'>
                      <i class="fa-solid fa-rotate-left me-1"></i> Re-open
                    </button>
                    <?php if ($isRefunded): ?>
                      <button type="button" class="btn btn-sm btn-outline-info rounded-pill px-2 py-1 shadow-sm fw-semibold" title="View Refund History & Receipt" onclick="openRefundHistoryModal(<?= $b['id'] ?>)">
                        <i class="fa-solid fa-clock-rotate-left me-1"></i> Refund Log
                      </button>
                    <?php elseif ($adv > 0): ?>
                      <button type="button" class="btn btn-sm btn-outline-warning rounded-pill px-2 py-1 shadow-sm fw-semibold" title="Process Refund for Advance" onclick='openCancelRefundModal(<?= json_encode($cancelPayload, JSON_HEX_APOS | JSON_HEX_QUOT) ?>)'>
                        <i class="fa-solid fa-rotate-left me-1"></i> Refund
                      </button>
                    <?php endif; ?>
                  <?php endif; ?>
                </div>
              </td>
            </tr>
            <?php
        }
    }
    return ob_get_clean();
}

/**
 * Render the pagination footer bar for Bookings Management.
 */
function renderBookingsPaginationHtml($bookingPage, $totalBookingPages, $totalBookingRows, $bookingOffset, $shownCount, $bookingFilter, $bookingSearch) {
    $startNum = $totalBookingRows > 0 ? ($bookingOffset + 1) : 0;
    $endNum   = min($bookingOffset + $shownCount, $totalBookingRows);
    $urlParams = '&booking_filter=' . urlencode($bookingFilter) . (!empty($bookingSearch) ? '&booking_search=' . urlencode($bookingSearch) : '');

    ob_start();
    ?>
    <div class="p-3 bg-white border-top d-flex justify-content-between align-items-center flex-wrap gap-3">
      <div class="text-muted small">
        Showing <strong><?= $startNum ?></strong> to <strong><?= $endNum ?></strong> of <strong><?= $totalBookingRows ?></strong> bookings
        <?php if ($totalBookingPages > 1): ?>
          <span class="ms-2 badge bg-light text-secondary border">Page <?= $bookingPage ?> of <?= $totalBookingPages ?></span>
        <?php endif; ?>
      </div>

      <?php if ($totalBookingPages > 1): ?>
        <?php
          $startPage = max(1, $bookingPage - 2);
          $endPage   = min($totalBookingPages, $bookingPage + 2);
        ?>
        <nav aria-label="Bookings Pagination">
          <ul class="pagination pagination-sm mb-0">
            <li class="page-item <?= ($bookingPage <= 1) ? 'disabled' : '' ?>">
              <a class="page-link rounded-pill px-3 me-1 <?= ($bookingPage <= 1) ? 'text-muted' : 'text-dark' ?>"
                 href="dashboard.php?booking_page=<?= max(1, $bookingPage - 1) ?><?= $urlParams ?>#view-bookings"
                 onclick="event.preventDefault(); fetchBookingsPage(<?= max(1, $bookingPage - 1) ?>);">
                <i class="fa-solid fa-chevron-left me-1"></i> Prev
              </a>
            </li>

            <?php if ($startPage > 1): ?>
              <li class="page-item"><a class="page-link rounded-circle mx-1 text-center text-dark" style="width:32px;height:32px;padding:5px 0;line-height:20px;" href="dashboard.php?booking_page=1<?= $urlParams ?>#view-bookings" onclick="event.preventDefault(); fetchBookingsPage(1);">1</a></li>
              <?php if ($startPage > 2): ?><li class="page-item disabled"><span class="page-link border-0 text-muted">&hellip;</span></li><?php endif; ?>
            <?php endif; ?>

            <?php for ($bp = $startPage; $bp <= $endPage; $bp++): ?>
              <li class="page-item <?= ($bp === $bookingPage) ? 'active' : '' ?>">
                <a class="page-link rounded-circle mx-1 text-center <?= ($bp === $bookingPage) ? 'bg-success border-success text-white fw-bold' : 'text-dark' ?>"
                   style="width:32px;height:32px;padding:5px 0;line-height:20px;"
                   href="dashboard.php?booking_page=<?= $bp ?><?= $urlParams ?>#view-bookings"
                   onclick="event.preventDefault(); fetchBookingsPage(<?= $bp ?>);">
                  <?= $bp ?>
                </a>
              </li>
            <?php endfor; ?>

            <?php if ($endPage < $totalBookingPages): ?>
              <?php if ($endPage < $totalBookingPages - 1): ?><li class="page-item disabled"><span class="page-link border-0 text-muted">&hellip;</span></li><?php endif; ?>
              <li class="page-item"><a class="page-link rounded-circle mx-1 text-center text-dark" style="width:32px;height:32px;padding:5px 0;line-height:20px;" href="dashboard.php?booking_page=<?= $totalBookingPages ?><?= $urlParams ?>#view-bookings" onclick="event.preventDefault(); fetchBookingsPage(<?= $totalBookingPages ?>);"><?= $totalBookingPages ?></a></li>
            <?php endif; ?>

            <li class="page-item <?= ($bookingPage >= $totalBookingPages) ? 'disabled' : '' ?>">
              <a class="page-link rounded-pill px-3 ms-1 <?= ($bookingPage >= $totalBookingPages) ? 'text-muted' : 'text-dark' ?>"
                 href="dashboard.php?booking_page=<?= min($totalBookingPages, $bookingPage + 1) ?><?= $urlParams ?>#view-bookings"
                 onclick="event.preventDefault(); fetchBookingsPage(<?= min($totalBookingPages, $bookingPage + 1) ?>);">
                Next <i class="fa-solid fa-chevron-right ms-1"></i>
              </a>
            </li>
          </ul>
        </nav>
      <?php endif; ?>
    </div>
    <?php
    return ob_get_clean();
}
