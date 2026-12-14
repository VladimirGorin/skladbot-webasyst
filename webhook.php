<?php

error_reporting(E_ALL);
ini_set('display_errors', '0');
ini_set('log_errors', '1');

ini_set('error_log', __DIR__ . '/wa-log/webhook_errors.log');

register_shutdown_function(function () {
    $error = error_get_last();

    if ($error !== null) {
        error_log(
            'FATAL: ' . $error['message'] .
            ' in ' . $error['file'] .
            ':' . $error['line']
        );
    }
});

$config = include(__DIR__ . '/wa-config/db.php');
$db = $config['default'];
$mysqli = new mysqli($db['host'], $db['user'], $db['password'], $db['database']);
if ($mysqli->connect_error)
    die('DB Error');

$res = $mysqli->query("SELECT name, value FROM wa_app_settings WHERE app_id = 'shop.skladbot'");
$settings = array();
while ($row = $res->fetch_assoc())
    $settings[$row['name']] = $row['value'];
$secret = isset($settings['webhook_secret']) ? $settings['webhook_secret'] : '';

$body = file_get_contents('php://input');
$ts = isset($_SERVER['HTTP_X_SKLADBOT_TIMESTAMP']) ? $_SERVER['HTTP_X_SKLADBOT_TIMESTAMP'] : '';
$sig = isset($_SERVER['HTTP_X_SKLADBOT_SIGNATURE']) ? $_SERVER['HTTP_X_SKLADBOT_SIGNATURE'] : '';

if (empty($ts) || empty($sig)) {
    http_response_code(401);
    die(json_encode(['error' => 'Missing headers']));
}
$expected = 'sha256=' . hash_hmac('sha256', $ts . '.' . $body, $secret);
if (!hash_equals($expected, $sig)) {
    http_response_code(401);
    die(json_encode(['error' => 'Invalid signature']));
}
if (abs(time() - (int) $ts) > 300) {
    http_response_code(401);
    die(json_encode(['error' => 'Too old']));
}

$event = json_decode($body, true);
$log = "Event: " . $body . "\n";

if (isset($event['type']) && $event['type'] === 'stocks.updated') {
    foreach ($event['data']['items'] as $item) {
        $barcode = $mysqli->real_escape_string($item['barcode']);
        $quantity = (int) $item['quantity'];
        $sku = $mysqli->query("SELECT id FROM shop_product_skus WHERE sku = '{$barcode}'")->fetch_assoc();
        if ($sku) {
            $mysqli->query("UPDATE shop_product_stocks SET count = {$quantity} WHERE sku_id = {$sku['id']} AND stock_id = 1");
            $log .= "Stock {$barcode} -> {$quantity}\n";
        }
    }
} elseif (isset($event['type']) && $event['type'] === 'order.updated') {
    $order_id = $mysqli->real_escape_string($event['data']['id']);
    $sb_status = $event['data']['status'];

    // МАППИНГ СТАТУСОВ Skladbot -> Webasyst
    $status_map = array(
        'new' => 'new',
        'assembled' => 'processing', // В Webasyst это "В обработке" или "На сборку"
        'shipped' => 'completed',  // Если статуса "Отправлен" нет, ставим "Выполнен"
        'delivered' => 'completed',
        'cancelled' => 'cancelled'
    );
    $wa_status = isset($status_map[$sb_status]) ? $status_map[$sb_status] : 'new';

    $mysqli->query("UPDATE shop_order SET state_id = '{$wa_status}' WHERE id = '{$order_id}'");
    $log .= "Order {$order_id} -> {$sb_status} (WA: {$wa_status})\n";

    if (!empty($event['data']['delivery']['tracking_number'])) {
        $tn = $mysqli->real_escape_string($event['data']['delivery']['tracking_number']);
        $mysqli->query("INSERT INTO shop_order_params (order_id, name, value) VALUES ('{$order_id}', 'tracking_number', '{$tn}') ON DUPLICATE KEY UPDATE value = '{$tn}'");
        $log .= "Tracking {$order_id} -> {$tn}\n";
    }
}

file_put_contents(
    __DIR__ . '/wa-log/skladbot.log',
    date('Y-m-d H:i:s') . ' ' . $log . "\n",
    FILE_APPEND
);
http_response_code(200);
echo json_encode(array('status' => 'ok'));
