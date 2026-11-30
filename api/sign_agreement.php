<?php
/**
 * Standalone Online Rental Agreement E-Signature API
 * Petals Paradise Events LLC
 */

require_once __DIR__ . '/config.php';

header('Content-Type: application/json');
header('Access-Control-Allow-Origin: https://petalsparadiseevents.com');
header('Access-Control-Allow-Methods: POST, OPTIONS');
header('Access-Control-Allow-Headers: Content-Type');

if ($_SERVER['REQUEST_METHOD'] === 'OPTIONS') {
    http_response_code(200);
    exit;
}

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    http_response_code(405);
    echo json_encode(['error' => 'Method not allowed.']);
    exit;
}

$rawInput = file_get_contents('php://input');
$data = json_decode($rawInput, true);
if (!is_array($data)) {
    http_response_code(400);
    echo json_encode(['error' => 'Invalid request payload.']);
    exit;
}

$clean = function ($key, $max = 255) use ($data) {
    $v = isset($data[$key]) ? trim(strip_tags((string)$data[$key])) : '';
    return mb_substr($v, 0, $max);
};

$name        = $clean('name', 120);
$phone       = $clean('phone', 64);
$email       = strtolower(trim(filter_var($data['email'] ?? '', FILTER_SANITIZE_EMAIL)));
$eventDate   = $clean('event_date', 32);
$orderId     = $clean('order_id', 64);
$address     = $clean('address', 255);
$fulfillment = ($clean('fulfillment', 20) === 'Delivery') ? 'Delivery' : 'Pickup';
$sigMode     = ($clean('signature_mode', 10) === 'type') ? 'type' : 'draw';
$sigText     = $clean('signature_text', 120);
$agreed      = !empty($data['agreed']);
$version     = preg_replace('/[^0-9A-Za-z._-]/', '', $clean('agreement_version', 32)) ?: '2026-11-30';

if ($name === '' || $phone === '' || !filter_var($email, FILTER_VALIDATE_EMAIL) || $eventDate === '') {
    http_response_code(400);
    echo json_encode(['error' => 'Please complete Full Name, Phone Number, valid Email Address, and Event Date.']);
    exit;
}
if (!$agreed) {
    http_response_code(400);
    echo json_encode(['error' => 'Please check the box to confirm your agreement.']);
    exit;
}

$sigPngBytes = null;
$sigImageDataUrl = '';
if ($sigMode === 'draw') {
    $rawSig = (string)($data['signature_image'] ?? '');
    if (preg_match('/^data:image\/png;base64,([A-Za-z0-9+\/=]+)$/', $rawSig, $m)) {
        $decoded = base64_decode($m[1], true);
        if ($decoded !== false && strlen($decoded) > 100 && strlen($decoded) <= 260000) {
            $sigPngBytes = $decoded;
            $sigImageDataUrl = $rawSig;
        }
    }
    if ($sigPngBytes === null) {
        http_response_code(400);
        echo json_encode(['error' => 'Please draw your signature in the box or switch to Type Name.']);
        exit;
    }
    if ($sigText === '') $sigText = $name;
} else {
    if (mb_strlen($sigText) < 2) {
        http_response_code(400);
        echo json_encode(['error' => 'Please type your full name to sign.']);
        exit;
    }
}

$agreementId     = 'AG-' . date('Ymd') . '-' . str_pad((string)mt_rand(100, 999), 3, '0', STR_PAD_LEFT);
$signedAt        = date('Y-m-d H:i:s');
$signedAtDisplay = date('F j, Y \a\t g:i A') . ' ET';
$clientIp        = mb_substr((string)($_SERVER['REMOTE_ADDR'] ?? ''), 0, 64);
$userAgent       = mb_substr(strip_tags((string)($_SERVER['HTTP_USER_AGENT'] ?? '')), 0, 255);

// 1. Save to MySQL (auto-create table if needed)
$pdo = getDbConnection();
if ($pdo) {
    try {
        $pdo->exec("CREATE TABLE IF NOT EXISTS `rental_agreements` (
            `id` VARCHAR(64) PRIMARY KEY,
            `order_id` VARCHAR(64) DEFAULT '',
            `name` VARCHAR(255) NOT NULL,
            `email` VARCHAR(255) NOT NULL,
            `phone` VARCHAR(64) DEFAULT '',
            `event_date` VARCHAR(32) DEFAULT '',
            `fulfillment` VARCHAR(32) DEFAULT 'Pickup',
            `address` VARCHAR(255) DEFAULT '',
            `signature_mode` VARCHAR(16) DEFAULT 'draw',
            `signature_text` VARCHAR(255) DEFAULT '',
            `signature_image` MEDIUMTEXT,
            `agreement_version` VARCHAR(32) DEFAULT '',
            `signed_at` DATETIME NOT NULL,
            `client_ip` VARCHAR(64) DEFAULT '',
            `user_agent` VARCHAR(255) DEFAULT ''
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");

        $stmt = $pdo->prepare("INSERT INTO `rental_agreements` (
            `id`,`order_id`,`name`,`email`,`phone`,`event_date`,`fulfillment`,`address`,
            `signature_mode`,`signature_text`,`signature_image`,`agreement_version`,
            `signed_at`,`client_ip`,`user_agent`
        ) VALUES (?,?,?,?,?,?,?,?,?,?,?,?,?,?,?)");
        $stmt->execute([
            $agreementId, $orderId, $name, $email, $phone, $eventDate, $fulfillment, $address,
            $sigMode, $sigText, $sigImageDataUrl, $version,
            $signedAt, $clientIp, $userAgent
        ]);
    } catch (Exception $e) {
        // Continue with JSON backup & email delivery
    }
}

// 2. Save to protected JSON backup file
$backupFile = __DIR__ . '/signed_agreements.json';
$records = [];
if (file_exists($backupFile)) {
    $existing = json_decode((string)file_get_contents($backupFile), true);
    if (is_array($existing)) $records = $existing;
}
array_unshift($records, [
    'id'                => $agreementId,
    'order_id'          => $orderId,
    'name'              => $name,
    'email'             => $email,
    'phone'             => $phone,
    'event_date'        => $eventDate,
    'fulfillment'       => $fulfillment,
    'address'           => $address,
    'signature_mode'    => $sigMode,
    'signature_text'    => $sigText,
    'agreement_version' => $version,
    'signed_at'         => $signedAt,
    'client_ip'         => $clientIp,
]);
@file_put_contents($backupFile, json_encode($records, JSON_PRETTY_PRINT));

// 3. Build luxury signed agreement HTML email
$esc = fn($v) => htmlspecialchars((string)$v, ENT_QUOTES, 'UTF-8');

$sigVisualHtml = ($sigPngBytes !== null)
    ? "<img src='cid:signature_png' alt='Customer Signature' style='max-height: 85px; max-width: 280px; display: block; margin: 6px auto;' />"
    : "<div style='font-family: \"Brush Script MT\", \"Segoe Script\", Georgia, serif; font-size: 28px; color: #1d1916; padding: 6px 0;'>" . $esc($sigText) . "</div>";

$orderRow = $orderId !== '' ? "<tr><td style='padding:5px 0;color:#7a6a58;font-size:13px;'>Order ID</td><td style='padding:5px 0;color:#241e19;font-size:14px;font-weight:bold;text-align:right;'>" . $esc($orderId) . "</td></tr>" : '';
$addrRow  = $address !== '' ? "<tr><td style='padding:5px 0;color:#7a6a58;font-size:13px;'>Event / Delivery Address</td><td style='padding:5px 0;color:#241e19;font-size:14px;font-weight:bold;text-align:right;'>" . $esc($address) . "</td></tr>" : '';

$buildEmailHtml = function (bool $isAdmin) use ($esc, $agreementId, $name, $email, $phone, $eventDate, $fulfillment, $orderRow, $addrRow, $sigVisualHtml, $signedAtDisplay, $version, $clientIp) {
    $intro = $isAdmin
        ? "<p style='font-size:15px;color:#4a3f35;margin:0 0 18px;'><strong>" . $esc($name) . "</strong> has electronically signed the Petals Paradise Events LLC Rental Agreement.</p>"
        : "<p style='font-family:Georgia,serif;font-size:19px;color:#1d1916;margin:0 0 10px;'>Dear <strong>" . $esc($name) . "</strong>,</p>
           <p style='font-size:14.5px;color:#4a3f35;margin:0 0 20px;'>Thank you for signing the <strong>Petals Paradise Events LLC Rental Agreement</strong>. Please keep this email as your signed copy.</p>";

    $auditLine = $isAdmin
        ? "<div style='font-size:12px;color:#6b5b4d;margin-top:6px;'>IP Address: " . $esc($clientIp) . " &middot; Version: " . $esc($version) . "</div>"
        : "<div style='font-size:12px;color:#6b5b4d;margin-top:6px;'>Agreement Version: " . $esc($version) . "</div>";

    return "<!DOCTYPE html>
<html lang='en'>
<head><meta charset='utf-8'><title>Signed Rental Agreement</title></head>
<body style='margin:0;padding:24px 12px;background:#f7f3ec;font-family:\"Helvetica Neue\",Helvetica,Arial,sans-serif;color:#241e19;line-height:1.6;'>
  <table role='presentation' width='100%' cellpadding='0' cellspacing='0' border='0' style='background:#f7f3ec;'>
    <tr><td align='center'>
      <table role='presentation' width='600' cellpadding='0' cellspacing='0' border='0' style='max-width:600px;width:100%;background:#ffffff;border-radius:16px;overflow:hidden;border:1px solid #e6d7bd;'>
        <tr>
          <td style='background:#1d1916;padding:30px 28px;text-align:center;border-bottom:3px solid #d4af37;'>
            <div style='font-size:11px;letter-spacing:2.5px;text-transform:uppercase;color:#d4af37;font-weight:bold;margin-bottom:6px;'>&#10022; Luxury Event Decor &amp; Rentals &#10022;</div>
            <h1 style='font-family:Georgia,serif;font-size:25px;color:#f5df9d;margin:0;'>&#127800; Petals Paradise Events LLC</h1>
            <div style='margin-top:14px;'><span style='display:inline-block;background:rgba(212,175,55,0.16);border:1px solid #d4af37;color:#f5df9d;font-size:12px;font-weight:bold;padding:5px 18px;border-radius:30px;'>&#9989; Rental Agreement Signed</span></div>
          </td>
        </tr>
        <tr>
          <td style='padding:28px 32px;'>
            {$intro}

            <div style='background:#fdf8ec;border:1px solid #d4af37;border-radius:10px;padding:14px;text-align:center;margin-bottom:20px;'>
              <div style='font-size:10px;text-transform:uppercase;letter-spacing:2px;color:#8a6d1c;font-weight:bold;'>Agreement Reference ID</div>
              <div style='font-family:monospace;font-size:20px;font-weight:bold;color:#b5891d;'>" . $esc($agreementId) . "</div>
            </div>

            <div style='background:#faf8f4;border:1px solid #ebe2d3;border-radius:10px;padding:16px 20px;margin-bottom:20px;'>
              <h3 style='font-family:Georgia,serif;font-size:16px;margin:0 0 10px;border-bottom:1px solid #e6d7bd;padding-bottom:6px;'>Renter &amp; Event Details</h3>
              <table role='presentation' width='100%' cellpadding='0' cellspacing='0' border='0'>
                <tr><td style='padding:5px 0;color:#7a6a58;font-size:13px;'>Renter Name</td><td style='padding:5px 0;color:#241e19;font-size:14px;font-weight:bold;text-align:right;'>" . $esc($name) . "</td></tr>
                <tr><td style='padding:5px 0;color:#7a6a58;font-size:13px;'>Email</td><td style='padding:5px 0;color:#241e19;font-size:14px;text-align:right;'>" . $esc($email) . "</td></tr>
                <tr><td style='padding:5px 0;color:#7a6a58;font-size:13px;'>Phone</td><td style='padding:5px 0;color:#241e19;font-size:14px;text-align:right;'>" . $esc($phone) . "</td></tr>
                <tr><td style='padding:5px 0;color:#7a6a58;font-size:13px;'>Event Date</td><td style='padding:5px 0;color:#241e19;font-size:14px;font-weight:bold;text-align:right;'>" . $esc($eventDate) . "</td></tr>
                <tr><td style='padding:5px 0;color:#7a6a58;font-size:13px;'>Fulfillment</td><td style='padding:5px 0;color:#241e19;font-size:14px;font-weight:bold;text-align:right;'>" . $esc($fulfillment) . "</td></tr>
                {$orderRow}
                {$addrRow}
              </table>
            </div>

            <div style='background:#f6fbf7;border:1.5px solid #9ae6b4;border-radius:10px;padding:16px 20px;text-align:center;margin-bottom:20px;'>
              <div style='font-size:11px;text-transform:uppercase;letter-spacing:1.5px;color:#276749;font-weight:bold;margin-bottom:6px;'>Electronic Signature</div>
              {$sigVisualHtml}
              <div style='font-size:13px;color:#2c241e;margin-top:6px;'><strong>" . $esc($name) . "</strong> &middot; Signed on " . $esc($signedAtDisplay) . "</div>
              {$auditLine}
            </div>

            <div style='background:#fdf9f0;border:1px solid #e4cfa0;border-left:4px solid #d4af37;border-radius:8px;padding:14px 16px;font-size:13px;color:#4a3f35;'>
              <strong style='color:#6e5210;'>Key Agreed Terms Summary:</strong>
              <ul style='margin:6px 0 0;padding-left:18px;'>
                <li>Full payment due at pickup (pickup orders) or at delivery before setup (delivery orders). No security deposit.</li>
                <li>Free cancellation any time before pickup or delivery.</li>
                <li>No late fee — courtesy reminder sent (unreturned items after 7 days with no response treated as lost).</li>
                <li>Items must be returned clean (cleaning fee if extra cleaning is required).</li>
                <li>Renter is responsible for damage, loss, or theft from receipt until return (billed at repair/replacement cost).</li>
                <li>Governed by the laws of the Commonwealth of Virginia (Loudoun County).</li>
              </ul>
            </div>
          </td>
        </tr>
        <tr>
          <td style='background:#faf6ee;border-top:1px solid #e6d7bd;padding:18px;text-align:center;font-size:12.5px;color:#7a6a58;'>
            <strong>Petals Paradise Events LLC</strong> &middot; Mounika Biragoni &middot; Ashburn, VA<br>
            Phone: +1 848-448-6993 &middot; <a href='https://petalsparadiseevents.com' style='color:#b5891d;text-decoration:none;font-weight:bold;'>petalsparadiseevents.com</a>
          </td>
        </tr>
      </table>
    </td></tr>
  </table>
</body>
</html>";
};

// Helper to send HTML email with optional inline PNG signature (works in Gmail, Apple Mail, Outlook)
$sendSignedEmail = function (string $to, string $subject, string $html, string $replyTo, ?string $pngBytes) {
    if ($pngBytes === null) {
        $headers = "MIME-Version: 1.0\r\n"
                 . "Content-Type: text/html; charset=UTF-8\r\n"
                 . "From: Petals Paradise Events <contact@petalsparadiseevents.com>\r\n"
                 . "Reply-To: {$replyTo}\r\n"
                 . "X-Mailer: PHP/" . phpversion();
        return @mail($to, $subject, $html, $headers);
    }
    $boundary = 'ppe_sig_' . bin2hex(random_bytes(8));
    $headers = "MIME-Version: 1.0\r\n"
             . "Content-Type: multipart/related; boundary=\"{$boundary}\"\r\n"
             . "From: Petals Paradise Events <contact@petalsparadiseevents.com>\r\n"
             . "Reply-To: {$replyTo}\r\n"
             . "X-Mailer: PHP/" . phpversion();

    $body = "--{$boundary}\r\n"
          . "Content-Type: text/html; charset=UTF-8\r\n"
          . "Content-Transfer-Encoding: base64\r\n\r\n"
          . chunk_split(base64_encode($html)) . "\r\n"
          . "--{$boundary}\r\n"
          . "Content-Type: image/png; name=\"signature.png\"\r\n"
          . "Content-Transfer-Encoding: base64\r\n"
          . "Content-ID: <signature_png>\r\n"
          . "Content-Disposition: inline; filename=\"signature.png\"\r\n\r\n"
          . chunk_split(base64_encode($pngBytes)) . "\r\n"
          . "--{$boundary}--";

    return @mail($to, $subject, $body, $headers);
};

// Send copy to customer
$custSubject = "🌸 Signed Rental Agreement Copy: {$agreementId} - Petals Paradise Events LLC";
$sendSignedEmail($email, $custSubject, $buildEmailHtml(false), 'contact@petalsparadiseevents.com', $sigPngBytes);

// Send copy to owners/admins
$adminSubject = "✍️ Rental Agreement Signed: {$name} ({$agreementId})";
$adminHtml = $buildEmailHtml(true);
$notifList = !empty($notificationEmails) && is_array($notificationEmails)
    ? $notificationEmails
    : ['contact@petalsparadiseevents.com', 'biragonimounika@gmail.com'];
foreach ($notifList as $recipient) {
    if (!empty($recipient)) {
        $sendSignedEmail($recipient, $adminSubject, $adminHtml, $email, $sigPngBytes);
    }
}

// Instant push alert to owner's phone
smsOwner("PPE AGREEMENT SIGNED! {$agreementId} | {$name} | {$phone} | Event:{$eventDate}" . ($orderId ? " | Order:{$orderId}" : ""));

echo json_encode([
    'success'           => true,
    'agreement_id'      => $agreementId,
    'signed_at'         => $signedAt,
    'signed_at_display' => $signedAtDisplay,
    'message'           => 'Rental Agreement signed successfully.'
]);
