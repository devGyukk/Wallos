<?php
require_once 'includes/header.php';
require_once 'includes/getdbkeys.php';
require_once 'includes/html_text.php';
require_once 'includes/logo_theme_variant.php';
require_once 'includes/monthly_payments.php';

$today = new DateTime('today');
$month = getMonthlyPayments($db, $userId, $today);
$subscriptions = array_merge(array_column($month['payments'], 'subscription'), $month['other']);
$mainCurrencyId = (int) $userData['main_currency'];
$code = $currencies[$mainCurrencyId]['code'];
$percentDebited = $month['total'] > 0 ? round($month['debited'] / $month['total'] * 100, 2) : 0;

// Without exchange rates the totals would add up different currencies.
$showCantConvertErrorMessage = false;
if (count(array_unique(array_column($subscriptions, 'currency_id'))) > 1) {
  $stmt = $db->prepare("SELECT api_key FROM fixer WHERE user_id = :userId");
  $stmt->bindValue(':userId', $userId, SQLITE3_INTEGER);
  $showCantConvertErrorMessage = $stmt->execute()->fetchArray(SQLITE3_ASSOC) === false;
}

function formatPaymentDate($date, $lang, $pattern)
{
  try {
    $dateFormatter = new IntlDateFormatter($lang, IntlDateFormatter::SHORT, IntlDateFormatter::NONE, null, null, $pattern);
  } catch (Throwable $e) {
    $dateFormatter = new IntlDateFormatter('en', IntlDateFormatter::SHORT, IntlDateFormatter::NONE, null, null, $pattern);
  }

  return htmlspecialchars($dateFormatter->format(new DateTime($date)), ENT_QUOTES, 'UTF-8');
}

function renderPaymentIdentity($subscription)
{
  $name = htmlSafe($subscription['name']);
  ?>
  <span class="payment-logo">
    <?php
    if (!empty($subscription['logo'])) {
      $variant = !empty($subscription['logo_variant']) ? 'images/uploads/logos/' . $subscription['logo_variant'] : null;
      echo renderThemedLogoImg('images/uploads/logos/' . $subscription['logo'], $variant, $subscription['logo_text_color'] ?? null, '', 'alt=""');
    }
    ?>
  </span>
  <button type="button" class="month-payment-name" onClick="showSubscriptionDetails(event, <?= (int) $subscription['id'] ?>)"><?= $name ?></button>
  <?php
}

function renderPaymentPrice($subscription, $amount, $mainCurrencyId, $currencies)
{
  $currencyId = (int) $subscription['currency_id'];
  ?>
  <span class="payment-price">
    <?= CurrencyFormatter::format($amount, $currencies[$mainCurrencyId]['code']) ?>
    <?php if ($currencyId !== $mainCurrencyId && isset($currencies[$currencyId])) { ?>
      <small><?= CurrencyFormatter::format($subscription['price'], $currencies[$currencyId]['code']) ?></small>
    <?php } ?>
  </span>
  <?php
}
?>

<section class="contain payments-page">
  <?php if ($showCantConvertErrorMessage) { ?>
    <div class="error-box">
      <div class="error-message">
        <i class="fa-solid fa-exclamation-circle"></i>
        <?= translate('cant_convert_currency', $i18n) ?>
      </div>
    </div>
  <?php } ?>

  <div class="split-header">
    <h2><?= translate('monthly_payments', $i18n) ?></h2>
    <span class="payments-month"><?= translate('month-' . $today->format('m'), $i18n) ?> <?= $today->format('Y') ?></span>
  </div>

  <?php if ($subscriptions === []) { ?>
    <div class="empty-page">
      <img src="images/siteimages/empty.png" alt="" />
      <p><?= translate('no_subscriptions_yet', $i18n) ?></p>
    </div>
  <?php } else { ?>
    <div class="statistics">
      <div class="statistic">
        <span id="payments-total"><?= CurrencyFormatter::format($month['total'], $code) ?></span>
        <div class="title"><?= translate('monthly_total', $i18n) ?></div>
      </div>
      <div class="statistic">
        <span id="payments-debited"><?= CurrencyFormatter::format($month['debited'], $code) ?></span>
        <div class="title"><?= translate('already_debited', $i18n) ?> (<bdi id="payments-count"><?= $month['debitedCount'] ?> / <?= count($month['payments']) ?></bdi>)</div>
      </div>
      <div class="statistic">
        <span id="payments-remaining"><?= CurrencyFormatter::format($month['remaining'], $code) ?></span>
        <div class="title"><?= translate('left_to_debit', $i18n) ?></div>
      </div>
    </div>
    <div class="payments-progress"><span id="payments-progress" style="width: <?= $percentDebited ?>%"></span></div>

    <?php if ($month['payments'] !== []) { ?>
      <ul class="month-payments">
        <?php foreach ($month['payments'] as $payment) { ?>
          <li class="payment-row<?= $payment['debited'] ? ' debited' : '' ?>">
            <span class="payment-date"><?= formatPaymentDate($payment['date'], $lang, 'd MMM') ?></span>
            <?php renderPaymentIdentity($payment['subscription']); ?>
            <?php renderPaymentPrice($payment['subscription'], $payment['amount'], $mainCurrencyId, $currencies); ?>
            <button type="button" class="payment-toggle" aria-pressed="<?= $payment['debited'] ? 'true' : 'false' ?>"
              aria-label="<?= translate('already_debited', $i18n) ?>: <?= htmlSafe($payment['subscription']['name']) ?>"
              data-id="<?= (int) $payment['subscription']['id'] ?>" data-date="<?= $payment['date'] ?>"
              onClick="toggleDebited(this)">
              <span class="when-debited"><i class="fa-solid fa-circle-check"></i> <?= translate('already_debited', $i18n) ?></span>
              <span class="when-pending"><i class="fa-regular fa-circle"></i> <?= translate('not_debited_yet', $i18n) ?></span>
            </button>
          </li>
        <?php } ?>
      </ul>
    <?php } ?>

    <?php if ($month['other'] !== []) { ?>
      <h3><?= translate('no_payment_this_month', $i18n) ?></h3>
      <ul class="month-payments">
        <?php foreach ($month['other'] as $subscription) { ?>
          <li class="payment-row other">
            <span class="payment-date"><?= $subscription['next_payment'] ? formatPaymentDate($subscription['next_payment'], $lang, 'd MMM yyyy') : '' ?></span>
            <?php renderPaymentIdentity($subscription); ?>
            <?php renderPaymentPrice($subscription, wallos_convert_price($subscription['price'], $subscription['currency_id'], $db, $userId), $mainCurrencyId, $currencies); ?>
          </li>
        <?php } ?>
      </ul>
    <?php } ?>
  <?php } ?>
</section>

<?php require_once 'includes/subscription_details_popup.php'; ?>
<script src="scripts/payments.js?<?= $version ?>"></script>
<?php
require_once 'includes/footer.php';
?>
