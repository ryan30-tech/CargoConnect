<?php
// download_receipt.php
// Printable HTML receipt for a booking, restricted to its own customer.
require_once 'config.php';

if (empty($_SESSION['user_id'])) {
    http_response_code(401);
    echo 'Please log in to view this receipt.';
    exit();
}

$user_id    = $_SESSION['user_id'];
$booking_id = (int)($_GET['booking_id'] ?? 0);

$stmt = $conn->prepare(
    "SELECT b.id, b.ref_number, b.origin, b.destination, b.pickup_date,
            b.cargo_type, b.cargo_details, b.priority,
            b.status, b.price_kes, b.created_at, b.delivered_at,
            u.full_name AS customer_name, u.email AS customer_email,
            u.phone AS customer_phone, u.company AS customer_company,
            r.full_name AS recipient_name, r.phone AS recipient_phone,
            p.mpesa_receipt, p.completed_at AS paid_at
     FROM bookings b
     JOIN users u ON b.user_id = u.id
     JOIN recipients r ON b.recipient_id = r.id
     LEFT JOIN payments p ON p.booking_id = b.id AND p.status = 'completed'
     WHERE b.id = ? AND b.user_id = ?
     ORDER BY p.completed_at DESC
     LIMIT 1"
);
$stmt->bind_param("ii", $booking_id, $user_id);
$stmt->execute();
$b = $stmt->get_result()->fetch_assoc();
$stmt->close();
$conn->close();

function h($s) { return htmlspecialchars($s ?? '', ENT_QUOTES, 'UTF-8'); }

if (!$b) {
    http_response_code(404);
    echo '<!DOCTYPE html><html><head><meta charset="UTF-8"><title>Receipt not found</title></head>
    <body style="font-family:sans-serif; text-align:center; padding:4rem; color:#334155;">
      <h2>Receipt not found</h2><p>This shipment does not exist or does not belong to your account.</p>
    </body></html>';
    exit();
}

$statusLabels = [
    'pending'          => 'Pending',
    'confirmed'        => 'Confirmed',
    'in_transit'       => 'In transit',
    'awaiting_payment' => 'Awaiting payment',
    'delivered'        => 'Delivered',
    'cancelled'        => 'Cancelled',
];
$statusLabel = $statusLabels[$b['status']] ?? $b['status'];
$issueDate   = date('d M Y', strtotime($b['created_at']));
$total       = number_format((float)$b['price_kes'], 2);
$isPaid      = !empty($b['paid_at']);
?>
<!DOCTYPE html>
<html lang="en">
<head>
<meta charset="UTF-8">
<title>Receipt <?= h($b['ref_number']) ?> — CargoConnect</title>
<link href="https://fonts.googleapis.com/css2?family=Syne:wght@700;800&family=DM+Sans:wght@400;500;700&display=swap" rel="stylesheet">
<style>
  *, *::before, *::after { box-sizing: border-box; margin: 0; padding: 0; }
  body { font-family: 'DM Sans', sans-serif; background: #f1f5f9; color: #1e293b; padding: 2rem; }
  .sheet { max-width: 720px; margin: 0 auto; background: #fff; border-radius: 14px; border: 1px solid #e2e8f0; padding: 2.5rem; }
  .toolbar { max-width: 720px; margin: 0 auto 1rem; display: flex; justify-content: flex-end; gap: 10px; }
  .toolbar button { font-family: 'DM Sans', sans-serif; font-size: 13px; font-weight: 600; padding: 9px 16px; border-radius: 8px; border: 1px solid #cbd5e1; background: #fff; color: #334155; cursor: pointer; }
  .toolbar button.primary { background: #f97316; border-color: #f97316; color: #fff; }
  .head { display: flex; justify-content: space-between; align-items: flex-start; padding-bottom: 1.5rem; border-bottom: 2px solid #f1f5f9; margin-bottom: 1.5rem; }
  .brand { display: flex; align-items: center; gap: 10px; }
  .brand-logo { width: 38px; height: 38px; background: #f97316; border-radius: 9px; display: flex; align-items: center; justify-content: center; }
  .brand-name { font-family: 'Syne', sans-serif; font-size: 18px; font-weight: 800; color: #0f172a; }
  .brand-name span { color: #f97316; }
  .doc-title { text-align: right; }
  .doc-title h1 { font-family: 'Syne', sans-serif; font-size: 22px; font-weight: 800; letter-spacing: 1px; color: #0f172a; }
  .doc-title div { font-size: 12px; color: #64748b; margin-top: 4px; }
  .grid2 { display: grid; grid-template-columns: 1fr 1fr; gap: 1.5rem; margin-bottom: 1.5rem; }
  .block h3 { font-size: 11px; font-weight: 700; color: #94a3b8; text-transform: uppercase; letter-spacing: 1px; margin-bottom: 6px; }
  .block p { font-size: 13px; line-height: 1.6; color: #334155; }
  table { width: 100%; border-collapse: collapse; margin-bottom: 1.5rem; }
  th { text-align: left; font-size: 11px; text-transform: uppercase; letter-spacing: .5px; color: #94a3b8; padding: 8px 0; border-bottom: 2px solid #f1f5f9; }
  td { font-size: 13px; padding: 10px 0; border-bottom: 1px solid #f1f5f9; color: #334155; }
  .badge { display: inline-block; font-size: 11px; font-weight: 700; padding: 3px 10px; border-radius: 20px; }
  .badge-paid, .badge-delivered { background: #dcfce7; color: #16a34a; }
  .badge-unpaid, .badge-cancelled { background: #fee2e2; color: #dc2626; }
  .badge-pending, .badge-confirmed, .badge-in_transit, .badge-awaiting_payment { background: #fef3c7; color: #b45309; }
  .totals { display: flex; justify-content: flex-end; margin-bottom: 1.5rem; }
  .totals table { width: 260px; margin: 0; }
  .totals td { font-size: 14px; }
  .totals .amount { text-align: right; font-weight: 700; color: #0f172a; }
  .totals .grand td { border-top: 2px solid #0f172a; border-bottom: none; font-family: 'Syne', sans-serif; font-size: 16px; font-weight: 800; padding-top: 12px; }
  .foot { text-align: center; font-size: 12px; color: #94a3b8; padding-top: 1rem; border-top: 1px solid #f1f5f9; }
  @media print {
    body { background: #fff; padding: 0; }
    .toolbar { display: none; }
    .sheet { border: none; padding: 0; max-width: none; }
  }
</style>
</head>
<body>

  <div class="toolbar no-print">
    <button onclick="window.close()">← Close</button>
    <button class="primary" onclick="window.print()">🖨️ Print / Save as PDF</button>
  </div>

  <div class="sheet">
    <div class="head">
      <div class="brand">
        <div class="brand-logo">
          <svg width="20" height="20" viewBox="0 0 24 24" fill="none">
            <path d="M2 7h13l5 5v5H2V7z" fill="#fff" opacity="0.9"/>
            <path d="M2 7l3-4h10l5 4" stroke="#fff" stroke-width="1.5" fill="none"/>
            <circle cx="7" cy="17" r="2" fill="#f97316" stroke="#fff" stroke-width="1"/>
            <circle cx="16" cy="17" r="2" fill="#f97316" stroke="#fff" stroke-width="1"/>
          </svg>
        </div>
        <div class="brand-name">Cargo<span>Connect</span></div>
      </div>
      <div class="doc-title">
        <h1>RECEIPT</h1>
        <div>#<?= h($b['ref_number']) ?></div>
        <div>Issued <?= h($issueDate) ?></div>
      </div>
    </div>

    <div class="grid2">
      <div class="block">
        <h3>Billed to</h3>
        <p>
          <strong><?= h($b['customer_name']) ?></strong><br>
          <?= h($b['customer_email']) ?><br>
          <?= h($b['customer_phone']) ?><br>
          <?= $b['customer_company'] ? h($b['customer_company']) . '<br>' : '' ?>
        </p>
      </div>
      <div class="block">
        <h3>Recipient</h3>
        <p>
          <strong><?= h($b['recipient_name']) ?></strong><br>
          <?= h($b['recipient_phone']) ?>
        </p>
      </div>
    </div>

    <table>
      <thead><tr><th>Description</th><th>Details</th></tr></thead>
      <tbody>
        <tr><td>Route</td><td><?= h($b['origin']) ?> → <?= h($b['destination']) ?></td></tr>
        <tr><td>Pickup date</td><td><?= h($b['pickup_date']) ?></td></tr>
        <tr><td>Cargo type</td><td><?= h($b['cargo_type']) ?></td></tr>
        <tr><td>Cargo details</td><td><?= h($b['cargo_details'] ?: '—') ?></td></tr>
        <tr><td>Priority</td><td><?= h(ucfirst($b['priority'])) ?></td></tr>
        <tr><td>Shipment status</td><td><span class="badge badge-<?= h($b['status']) ?>"><?= h($statusLabel) ?></span></td></tr>
        <tr><td>Payment status</td><td><span class="badge <?= $isPaid ? 'badge-paid' : 'badge-unpaid' ?>"><?= $isPaid ? 'Paid' : 'Unpaid' ?></span></td></tr>
        <?php if ($b['mpesa_receipt']): ?>
        <tr><td>M-Pesa receipt</td><td><?= h($b['mpesa_receipt']) ?></td></tr>
        <?php endif; ?>
        <?php if ($b['paid_at']): ?>
        <tr><td>Paid on</td><td><?= h(date('d M Y, H:i', strtotime($b['paid_at']))) ?></td></tr>
        <?php endif; ?>
      </tbody>
    </table>

    <div class="totals">
      <table>
        <tr class="grand"><td>Total paid</td><td class="amount">KES <?= h($total) ?></td></tr>
      </table>
    </div>

    <div class="foot">Thank you for shipping with CargoConnect.</div>
  </div>

</body>
</html>
