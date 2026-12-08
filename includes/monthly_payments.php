<?php

// Payments of the current calendar month, and whether each one has already
// left the account. Shared by payments.php and its endpoint.

require_once __DIR__ . '/budget_period_calculations.php';
require_once __DIR__ . '/upcoming_payments.php';

/**
 * Due dates (Y-m-d) of a subscription in the month containing $today.
 */
function getMonthlyPaymentDates(array $subscription, DateTime $today)
{
    $monthStart = new DateTime($today->format('Y-m-01'));
    $monthEnd = new DateTime($today->format('Y-m-t'));
    $nextPayment = trim((string) ($subscription['next_payment'] ?? ''));
    $startDate = trim((string) ($subscription['start_date'] ?? ''));
    $isManual = (int) $subscription['cycle'] !== 5 && (int) $subscription['auto_renew'] !== 1;

    // Renewing a manual subscription moves next_payment on, but the payment
    // made this month still belongs to it. Walk it like an automatic one and
    // drop whatever comes after next_payment, which nobody agreed to yet.
    $subscription['auto_renew'] = 1;

    $dates = [];
    foreach (getSubscriptionOccurrencesInRange($subscription, $monthStart, $monthEnd) as $occurrence) {
        $date = $occurrence->format('Y-m-d');
        if (($startDate !== '' && $date < $startDate) || ($isManual && $date > $nextPayment)) {
            continue;
        }
        $dates[] = $date;
    }

    return $dates;
}

/**
 * Status of a payment when the user has not overridden it.
 */
function isPaymentDebitedByDefault(array $subscription, $dueDate, DateTime $today)
{
    $cycle = (int) $subscription['cycle'];
    $isNextPayment = $dueDate === trim($subscription['next_payment']);

    if ($isNextPayment && isPaidThisCycle($subscription['paid_at'] ?? null, $cycle, (int) $subscription['frequency'], $dueDate)) {
        return true;
    }

    // A manual renewal that is past its date is overdue, not paid.
    if ($isNextPayment && $cycle !== 5 && (int) $subscription['auto_renew'] !== 1) {
        return false;
    }

    // Due today still counts as pending, like the calendar's amount due.
    return $dueDate < $today->format('Y-m-d');
}

/**
 * @return array{payments: array, other: array, total: float, debited: float, remaining: float, debitedCount: int}
 *         "other" holds the active subscriptions with no payment this month.
 */
function getMonthlyPayments($db, $userId, DateTime $today)
{
    $overrides = [];
    $stmt = $db->prepare('SELECT ps.subscription_id, ps.due_date, ps.debited
        FROM subscription_payment_status ps
        INNER JOIN subscriptions s ON s.id = ps.subscription_id
        WHERE s.user_id = :userId AND ps.due_date BETWEEN :monthStart AND :monthEnd');
    $stmt->bindValue(':userId', $userId, SQLITE3_INTEGER);
    $stmt->bindValue(':monthStart', $today->format('Y-m-01'), SQLITE3_TEXT);
    $stmt->bindValue(':monthEnd', $today->format('Y-m-t'), SQLITE3_TEXT);
    $result = $stmt->execute();
    while ($row = $result->fetchArray(SQLITE3_ASSOC)) {
        $overrides[$row['subscription_id']][$row['due_date']] = (bool) $row['debited'];
    }

    $month = ['payments' => [], 'other' => [], 'total' => 0.0, 'debited' => 0.0, 'remaining' => 0.0, 'debitedCount' => 0];

    $stmt = $db->prepare('SELECT * FROM subscriptions WHERE user_id = :userId AND inactive = 0 ORDER BY next_payment ASC, name COLLATE NOCASE ASC');
    $stmt->bindValue(':userId', $userId, SQLITE3_INTEGER);
    $result = $stmt->execute();
    while ($subscription = $result->fetchArray(SQLITE3_ASSOC)) {
        $dates = getMonthlyPaymentDates($subscription, $today);
        if ($dates === []) {
            $month['other'][] = $subscription;
            continue;
        }

        $amount = wallos_convert_price($subscription['price'], $subscription['currency_id'], $db, $userId);
        foreach ($dates as $date) {
            $debited = $overrides[$subscription['id']][$date]
                ?? isPaymentDebitedByDefault($subscription, $date, $today);

            $month['payments'][] = [
                'subscription' => $subscription,
                'date' => $date,
                'amount' => $amount,
                'debited' => $debited,
            ];
            $month['total'] += $amount;
            $month[$debited ? 'debited' : 'remaining'] += $amount;
            $month['debitedCount'] += $debited ? 1 : 0;
        }
    }

    usort($month['payments'], fn($a, $b) => [$a['date'], mb_strtolower($a['subscription']['name'])]
        <=> [$b['date'], mb_strtolower($b['subscription']['name'])]);

    return $month;
}

/**
 * Records whether a payment of the current month has left the account.
 *
 * @return bool False when the user has no such payment this month.
 */
function setMonthlyPaymentDebited($db, $userId, $subscriptionId, $dueDate, $debited, DateTime $today)
{
    $stmt = $db->prepare('SELECT * FROM subscriptions WHERE id = :id AND user_id = :userId AND inactive = 0');
    $stmt->bindValue(':id', $subscriptionId, SQLITE3_INTEGER);
    $stmt->bindValue(':userId', $userId, SQLITE3_INTEGER);
    $subscription = $stmt->execute()->fetchArray(SQLITE3_ASSOC);

    if ($subscription === false || !in_array($dueDate, getMonthlyPaymentDates($subscription, $today), true)) {
        return false;
    }

    // The next payment is the one "mark as paid" is about everywhere else in
    // the app, so keep both in step.
    if ($dueDate === trim($subscription['next_payment']) && (int) $subscription['cycle'] !== 5) {
        $subscription['paid_at'] = $debited ? $today->format('Y-m-d') : null;
        $stmt = $db->prepare('UPDATE subscriptions SET paid_at = :paidAt WHERE id = :id AND user_id = :userId');
        $stmt->bindValue(':paidAt', $subscription['paid_at'], $debited ? SQLITE3_TEXT : SQLITE3_NULL);
        $stmt->bindValue(':id', $subscriptionId, SQLITE3_INTEGER);
        $stmt->bindValue(':userId', $userId, SQLITE3_INTEGER);
        if (!$stmt->execute()) {
            return false;
        }
    }

    // Only store what the default would get wrong: a payment put back to
    // pending before its date must still turn debited once that date passes.
    if (isPaymentDebitedByDefault($subscription, $dueDate, $today) === $debited) {
        $stmt = $db->prepare('DELETE FROM subscription_payment_status WHERE subscription_id = :id AND due_date = :dueDate');
    } else {
        $stmt = $db->prepare('INSERT OR REPLACE INTO subscription_payment_status (subscription_id, due_date, debited) VALUES (:id, :dueDate, :debited)');
        $stmt->bindValue(':debited', $debited ? 1 : 0, SQLITE3_INTEGER);
    }
    $stmt->bindValue(':id', $subscriptionId, SQLITE3_INTEGER);
    $stmt->bindValue(':dueDate', $dueDate, SQLITE3_TEXT);

    return (bool) $stmt->execute();
}
