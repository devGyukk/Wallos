<?php
require_once '../../includes/connect_endpoint.php';
require_once '../../includes/validate_endpoint.php';
require_once '../../includes/currency_formatter.php';
require_once '../../includes/monthly_payments.php';

$data = json_decode(file_get_contents("php://input"), true);

$subscriptionId = $data['id'] ?? null;
$dueDate = $data['date'] ?? null;
$debited = $data['debited'] ?? null;
$today = new DateTime('today');

if (!is_int($subscriptionId) || !is_string($dueDate) || !is_bool($debited)
    || !setMonthlyPaymentDebited($db, $userId, $subscriptionId, $dueDate, $debited, $today)) {
    die(json_encode([
        "success" => false,
        "message" => translate("error", $i18n)
    ]));
}

$month = getMonthlyPayments($db, $userId, $today);

$stmt = $db->prepare('SELECT c.code FROM currencies c INNER JOIN user u ON c.id = u.main_currency WHERE u.id = :userId');
$stmt->bindValue(':userId', $userId, SQLITE3_INTEGER);
$code = $stmt->execute()->fetchArray(SQLITE3_ASSOC)['code'];

echo json_encode([
    "success" => true,
    "total" => CurrencyFormatter::format($month['total'], $code),
    "debited" => CurrencyFormatter::format($month['debited'], $code),
    "remaining" => CurrencyFormatter::format($month['remaining'], $code),
    "count" => $month['debitedCount'] . ' / ' . count($month['payments']),
    "percent" => $month['total'] > 0 ? round($month['debited'] / $month['total'] * 100, 2) : 0
]);
$db->close();
