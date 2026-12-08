<?php
/*
  The monthly payments page: what this month costs, what has already left the
  account, and what is still to come.
*/

require_once WALLOS_ROOT . '/includes/monthly_payments.php';

function monthly_payments_add($db, $id, array $fields, $userId = 1)
{
    $fields += ['price' => 10, 'cycle' => 3, 'frequency' => 1, 'auto_renew' => 1, 'inactive' => 0, 'currency' => 0,
        'start_date' => null, 'paid_at' => null];
    $stmt = $db->prepare('INSERT INTO subscriptions (id, name, price, currency_id, next_payment, cycle, frequency, auto_renew, inactive, start_date, paid_at, user_id)
        VALUES (:id, :name, :price, :currency, :next, :cycle, :frequency, :autoRenew, :inactive, :start, :paidAt, :userId)');
    $stmt->bindValue(':id', $id);
    $stmt->bindValue(':name', 'Subscription ' . $id);
    $stmt->bindValue(':price', $fields['price']);
    $stmt->bindValue(':currency', wallos_test_currency_id($userId, $fields['currency']));
    $stmt->bindValue(':next', $fields['next_payment']);
    $stmt->bindValue(':cycle', $fields['cycle']);
    $stmt->bindValue(':frequency', $fields['frequency']);
    $stmt->bindValue(':autoRenew', $fields['auto_renew']);
    $stmt->bindValue(':inactive', $fields['inactive']);
    $stmt->bindValue(':start', $fields['start_date']);
    $stmt->bindValue(':paidAt', $fields['paid_at']);
    $stmt->bindValue(':userId', $userId);
    $stmt->execute();
}

function monthly_payments_database()
{
    $db = wallos_test_open_database();
    wallos_test_create_user($db, 1, 'monthly');

    return $db;
}

/** @return array<string, bool> "id@date" => debited */
function monthly_payments_statuses($month)
{
    $statuses = [];
    foreach ($month['payments'] as $payment) {
        $statuses[$payment['subscription']['id'] . '@' . $payment['date']] = $payment['debited'];
    }

    return $statuses;
}

wallos_test('monthly payments: the total splits into debited and remaining by due date', function () {
    $db = monthly_payments_database();
    $today = new DateTime('2030-06-15');
    monthly_payments_add($db, 1, ['next_payment' => '2030-07-05', 'price' => 10]);
    monthly_payments_add($db, 2, ['next_payment' => '2030-06-15', 'price' => 20]);
    monthly_payments_add($db, 3, ['next_payment' => '2030-06-20', 'price' => 11, 'currency' => 1]);
    monthly_payments_add($db, 4, ['next_payment' => '2030-11-01', 'cycle' => 4, 'price' => 99]);
    monthly_payments_add($db, 5, ['next_payment' => '2030-06-20', 'inactive' => 1]);
    monthly_payments_add($db, 6, ['next_payment' => '2030-07-02', 'start_date' => '2030-06-10']);

    $month = getMonthlyPayments($db, 1, $today);

    assert_same(['1@2030-06-05' => true, '2@2030-06-15' => false, '3@2030-06-20' => false],
        monthly_payments_statuses($month), 'past dates are debited, today and later are pending');
    assert_equals(40.0, round($month['total'], 2), 'the total converts to the main currency');
    assert_equals(10.0, round($month['debited'], 2), 'debited amount');
    assert_equals(30.0, round($month['remaining'], 2), 'remaining amount');
    assert_same([6, 4], array_column($month['other'], 'id'), 'the rest is listed without counting');
    $db->close();
});

wallos_test('monthly payments: manual renewals stay pending until paid or renewed', function () {
    $db = monthly_payments_database();
    $today = new DateTime('2030-06-15');
    monthly_payments_add($db, 1, ['next_payment' => '2030-06-05', 'auto_renew' => 0]);
    monthly_payments_add($db, 2, ['next_payment' => '2030-07-05', 'auto_renew' => 0]);
    monthly_payments_add($db, 3, ['next_payment' => '2030-06-04', 'auto_renew' => 0, 'cycle' => 2]);

    assert_same(['3@2030-06-04' => false, '1@2030-06-05' => false, '2@2030-06-05' => true],
        monthly_payments_statuses(getMonthlyPayments($db, 1, $today)),
        'overdue is pending, renewed is debited, and nothing after next_payment is listed');
    $db->close();
});

wallos_test('monthly payments: each weekly payment is toggled on its own', function () {
    $db = monthly_payments_database();
    $today = new DateTime('2030-06-15');
    monthly_payments_add($db, 1, ['next_payment' => '2030-06-18', 'cycle' => 2, 'price' => 5]);

    assert_true(setMonthlyPaymentDebited($db, 1, 1, '2030-06-11', false, $today), 'a past payment can be put back');
    assert_true(setMonthlyPaymentDebited($db, 1, 1, '2030-06-25', true, $today), 'a later payment can be ticked early');

    $month = getMonthlyPayments($db, 1, $today);
    assert_same(['1@2030-06-04' => true, '1@2030-06-11' => false, '1@2030-06-18' => false, '1@2030-06-25' => true],
        monthly_payments_statuses($month), 'only the chosen payments change');
    assert_equals(10.0, $month['remaining'], 'the remaining amount follows');

    setMonthlyPaymentDebited($db, 1, 1, '2030-06-11', true, $today);
    assert_same(1, $db->querySingle('SELECT COUNT(*) FROM subscription_payment_status'),
        'going back to the default stores nothing');
    $db->close();
});

wallos_test('monthly payments: the next payment shares its status with mark as paid', function () {
    $db = monthly_payments_database();
    // isPaidThisCycle() reads the real clock, so this case does too.
    $today = new DateTime('today');
    $due = $today->format('Y-m-d');
    monthly_payments_add($db, 1, ['next_payment' => $due]);

    setMonthlyPaymentDebited($db, 1, 1, $due, true, $today);
    assert_same($due, $db->querySingle('SELECT paid_at FROM subscriptions WHERE id = 1'), 'ticking marks it as paid');
    assert_same(true, monthly_payments_statuses(getMonthlyPayments($db, 1, $today))['1@' . $due], 'and it reads back as debited');

    $db->exec('UPDATE subscriptions SET paid_at = NULL WHERE id = 1');
    assert_same(false, monthly_payments_statuses(getMonthlyPayments($db, 1, $today))['1@' . $due], 'unmarking elsewhere is honoured');
    $db->close();
});

wallos_test('monthly payments: foreign, unknown and deleted payments are refused or cleaned up', function () {
    $db = monthly_payments_database();
    wallos_test_create_user($db, 2, 'other');
    $today = new DateTime('2030-06-15');
    monthly_payments_add($db, 1, ['next_payment' => '2030-07-05']);

    assert_same(false, setMonthlyPaymentDebited($db, 2, 1, '2030-06-05', false, $today), "another user's subscription");
    assert_same(false, setMonthlyPaymentDebited($db, 1, 1, '2030-06-06', false, $today), 'a date with no payment');
    assert_same(0, $db->querySingle('SELECT COUNT(*) FROM subscription_payment_status'), 'nothing was written');

    setMonthlyPaymentDebited($db, 1, 1, '2030-06-05', false, $today);
    assert_same(1, $db->querySingle('SELECT COUNT(*) FROM subscription_payment_status'), 'the override is stored');
    $db->exec('DELETE FROM subscriptions WHERE id = 1');
    assert_same(0, $db->querySingle('SELECT COUNT(*) FROM subscription_payment_status'), 'deleting the subscription removes it');
    $db->close();
});
