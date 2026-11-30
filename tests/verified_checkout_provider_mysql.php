<?php
if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }

// Only connection-local temporary data is written; no gateway or accounting API is called.
$bootstrap = getenv('SSBHESABFA_TEST_BOOTSTRAP');
if (!$bootstrap || !is_file($bootstrap)) {
    fwrite(STDERR, "Set SSBHESABFA_TEST_BOOTSTRAP to a PrestaShop config.inc.php.\n");
    exit(2);
}
$_SERVER['HTTP_HOST'] = $_SERVER['SERVER_NAME'] = getenv('SSBHESABFA_TEST_HOST') ?: 'localhost';
require $bootstrap;
require_once dirname(__DIR__) . '/classes/HesabfaPrestashopRepository.php';

$db = Db::getInstance();
$table = _DB_PREFIX_ . 'ssbph_transaction';
if (!$db->execute('CREATE TEMPORARY TABLE `' . $table . '` (
    provider VARCHAR(32), id_shop INT, id_cart INT, id_order INT NULL, id_customer INT,
    id_currency INT, flow_version INT, verified_at DATETIME NULL, status VARCHAR(32),
    cart_amount DECIMAL(20,6), payment_amount DECIMAL(20,6), payment_order_id INT NULL,
    tracking_code VARCHAR(128), ref_num VARCHAR(128))')) {
    throw new RuntimeException('Cannot create the temporary checkout transaction table.');
}
$checks = 0;
$order = (object) array('id' => 42, 'id_shop' => 1, 'id_cart' => 71, 'id_customer' => 4);
$payment = (object) array('id_currency' => 1, 'amount' => 1100, 'transaction_id' => 'ref-42');
$base = array('provider' => 'digipay', 'id_shop' => 1, 'id_cart' => 71, 'id_order' => 42,
    'id_customer' => 4, 'id_currency' => 1, 'flow_version' => 2, 'verified_at' => '2026-11-30 10:00:00',
    'status' => 'order_created', 'cart_amount' => 1100, 'payment_amount' => 1100,
    'payment_order_id' => null, 'tracking_code' => 'ref-42', 'ref_num' => 'fallback-ref');
$assertProvider = static function (array $rows, $reference, $amount, $expected, $label) use ($db, $table, $order, $payment, &$checks) {
    $db->execute('DELETE FROM `' . $table . '`');
    foreach ($rows as $row) {
        if (!$db->insert('ssbph_transaction', $row, true)) { throw new RuntimeException('Temporary checkout fixture insert failed.'); }
    }
    $payment->transaction_id = $reference;
    $payment->amount = $amount;
    ++$checks;
    if (HesabfaPrestashopRepository::getVerifiedCheckoutProvider($order, $payment) !== $expected) {
        throw new RuntimeException($label);
    }
};
try {
    $assertProvider(array($base), 'ref-42', 1100, 'digipay', 'Verified standard website checkout must resolve its provider.');
    $assertProvider(array(array_replace($base, array('id_order' => null, 'status' => 'verified'))), 'ref-42', 1100, 'digipay', 'Confirmation before attaching the order must work.');
    foreach (array('digipay', 'tara', 'technopay', 'saman') as $provider) {
        $assertProvider(array(array_replace($base, array('provider' => $provider))), 'ref-42', 1100, $provider, 'Each verified provider is identified independently of its display name.');
    }
    $assertProvider(array(array_replace($base, array('tracking_code' => ''))), 'fallback-ref', 1100, 'digipay', 'An empty tracking code uses the verified provider reference.');
    foreach (array('id_shop' => 2, 'id_cart' => 72, 'id_order' => 43, 'id_customer' => 5,
        'id_currency' => 2, 'cart_amount' => 1101, 'status' => 'manual_review', 'verified_at' => null,
        'tracking_code' => 'other-reference', 'flow_version' => 4) as $key => $value) {
        $assertProvider(array(array_replace($base, array($key => $value))), 'ref-42', 1100, '', 'Wrong checkout identity must be rejected: ' . $key);
    }
    $assertProvider(array($base, $base), 'ref-42', 1100, '', 'Duplicate verified rows must require review.');
    $partial = array_replace($base, array('flow_version' => 3, 'cart_amount' => 1100, 'payment_amount' => 500, 'payment_order_id' => 42));
    $assertProvider(array($partial), 'digipay:ref-42', 500, 'digipay', 'Verified balance receipt uses its actual amount and provider-prefixed reference.');
    $assertProvider(array(array_replace($partial, array('payment_order_id' => null))), 'digipay:ref-42', 500, 'digipay', 'A verified initial deposit is a website order receipt.');
    foreach (array('payment_amount' => 501, 'payment_order_id' => 43, 'id_order' => null, 'provider' => 'tara', 'flow_version' => 4) as $key => $value) {
        $assertProvider(array(array_replace($partial, array($key => $value))), 'digipay:ref-42', 500, '', 'Wrong balance receipt identity must be rejected: ' . $key);
    }
    $assertProvider(array($partial), 'ref-42', 500, '', 'A balance receipt cannot reuse an unprefixed checkout reference.');
    echo json_encode(array('success' => true, 'checks' => $checks, 'external_operations' => 0)), PHP_EOL;
} finally {
    $db->execute('DROP TEMPORARY TABLE IF EXISTS `' . $table . '`');
}
