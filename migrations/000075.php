<?php

// Whether one payment of a subscription has left the account, for the monthly
// payments page. The status normally follows from the due date and paid_at, so
// a row only exists where the user said otherwise for that particular payment.
//
// Subscription ids are reused by SQLite and subscriptions are deleted from
// several places, so a trigger removes the rows along with the subscription.

$db->exec("CREATE TABLE IF NOT EXISTS subscription_payment_status (
    subscription_id INTEGER NOT NULL,
    due_date TEXT NOT NULL,
    debited INTEGER NOT NULL,
    PRIMARY KEY (subscription_id, due_date),
    FOREIGN KEY (subscription_id) REFERENCES subscriptions(id) ON DELETE CASCADE
)");

$db->exec("CREATE TRIGGER IF NOT EXISTS delete_subscription_payment_status
    AFTER DELETE ON subscriptions
    BEGIN
        DELETE FROM subscription_payment_status WHERE subscription_id = OLD.id;
    END");
