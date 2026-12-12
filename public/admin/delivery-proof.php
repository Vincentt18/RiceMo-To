<?php
declare(strict_types=1);
require_once __DIR__ . '/../../src/includes/bootstrap.php';
require_role(['admin']);

$orderId = filter_var($_GET['order_id'] ?? null, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
if ($orderId === false) {
    http_response_code(400);
    exit('Invalid order');
}

$stmt = db()->prepare('SELECT image_path FROM delivery_proofs WHERE order_id=?');
$stmt->execute([$orderId]);
$imagePath = $stmt->fetchColumn();
// '' = the photo was deleted after DeliveryProofRetention::KEEP_DAYS days; false = no proof for this order.
$photoState = $imagePath === false ? 'missing' : ($imagePath === '' ? 'deleted' : 'shown');

$deliveryProofPage = true;
$pageTitle = 'Delivery proof — Order #' . $orderId . ' | Rice Mo’To';
require __DIR__ . '/../../src/includes/head.php';
?>
<body class="delivery-proof-page">
  <header class="delivery-proof-header">
    <a class="delivery-proof-back" href="/admin/dashboard.php">
      <span aria-hidden="true">←</span>
      <span>Back to dashboard</span>
    </a>
    <h1>Delivery proof <span>Order #<?= (int) $orderId ?></span></h1>
  </header>
  <main class="delivery-proof-main">
    <?php if ($photoState === 'shown'): ?>
    <img
      class="delivery-proof-image"
      src="/api/deliveries/proof.php?order_id=<?= (int) $orderId ?>"
      alt="Delivery proof for order #<?= (int) $orderId ?>"
    >
    <?php elseif ($photoState === 'deleted'): ?>
    <p class="delivery-proof-message">This photo was deleted automatically <?= DeliveryProofRetention::KEEP_DAYS ?> days after the delivery, as the Privacy Notice says. The delivery record and cash handover are still kept.</p>
    <?php else: ?>
    <p class="delivery-proof-message">There is no delivery proof for this order.</p>
    <?php endif; ?>
  </main>
</body>
</html>
