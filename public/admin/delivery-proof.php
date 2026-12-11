<?php
declare(strict_types=1);
require_once __DIR__ . '/../../src/includes/bootstrap.php';
require_role(['admin']);

$orderId = filter_var($_GET['order_id'] ?? null, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
if ($orderId === false) {
    http_response_code(400);
    exit('Invalid order');
}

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
    <img
      class="delivery-proof-image"
      src="/api/deliveries/proof.php?order_id=<?= (int) $orderId ?>"
      alt="Delivery proof for order #<?= (int) $orderId ?>"
    >
  </main>
</body>
</html>
