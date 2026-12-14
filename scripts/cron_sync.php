<?php

error_reporting(E_ALL & ~E_DEPRECATED & ~E_NOTICE);
ini_set('display_errors', '0');
set_time_limit(55);

$base_dir = __DIR__;
$log_file = $base_dir . '/wa-log/cron_sync.log';
$lock_file = $base_dir . '/wa-log/cron_sync.lock';

if (!is_dir($base_dir . '/wa-log')) {
    mkdir($base_dir . '/wa-log', 0755, true);
}

$lock_handle = fopen($lock_file, 'c');

if (!$lock_handle || !flock($lock_handle, LOCK_EX | LOCK_NB)) {
    exit;
}

function skladbotLog($message)
{
    global $log_file;

    file_put_contents(
        $log_file,
        '[' . date('Y-m-d H:i:s') . '] ' . $message . PHP_EOL,
        FILE_APPEND
    );
}

function skladbotRetryDelay($attempts)
{
    return min(3600, 60 * (2 ** min(6, max(0, $attempts - 1))));
}

function skladbotSaveProductFailure($db, $product_id, $error)
{
    $row = $db->query(
        'SELECT attempts FROM shop_skladbot_product_sync WHERE product_id = ?',
        $product_id
    )->fetchAssoc();

    $attempts = $row ? ((int)$row['attempts'] + 1) : 1;
    $delay = skladbotRetryDelay($attempts);

    $next_attempt = date('Y-m-d H:i:s', time() + $delay);

    $db->query(
        'UPDATE shop_skladbot_product_sync
         SET attempts = ?, next_attempt = ?, last_error = ?, updated_at = ?
         WHERE product_id = ?',
        $attempts,
        $next_attempt,
        mb_substr((string)$error, 0, 4000),
        date('Y-m-d H:i:s'),
        $product_id
    );
}

function skladbotSaveOrderFailure($db, $order_id, $error)
{
    $row = $db->query(
        'SELECT attempts FROM shop_skladbot_order_sync WHERE order_id = ?',
        $order_id
    )->fetchAssoc();

    $attempts = $row ? ((int)$row['attempts'] + 1) : 1;
    $delay = skladbotRetryDelay($attempts);

    $next_attempt = date('Y-m-d H:i:s', time() + $delay);

    $db->query(
        'INSERT INTO shop_skladbot_order_sync
            (order_id, attempts, next_attempt, last_error, updated_at)
         VALUES (?, ?, ?, ?, ?)
         ON DUPLICATE KEY UPDATE
            attempts = VALUES(attempts),
            next_attempt = VALUES(next_attempt),
            last_error = VALUES(last_error),
            updated_at = VALUES(updated_at)',
        $order_id,
        $attempts,
        $next_attempt,
        mb_substr((string)$error, 0, 4000),
        date('Y-m-d H:i:s')
    );
}

try {
    ob_start();
    require_once($base_dir . '/wa.php');
    wa('shop');
    ob_end_clean();

    $plugin = wa('shop')->getPlugin('skladbot');

    if (!$plugin) {
        throw new Exception('Skladbot plugin not found');
    }

    $db = new waModel();

    $now = date('Y-m-d H:i:s');

    $stats = array(
        'products_sent' => 0,
        'products_skipped' => 0,
        'products_failed' => 0,
        'orders_sent' => 0,
        'orders_failed' => 0,
    );

    // Compare payload hashes rather than import timestamps.
    $products = $db->query('SELECT id, COALESCE(edit_datetime, create_datetime) AS edit_datetime FROM shop_product ORDER BY id')->fetchAll();
    $states = array();
    foreach ($db->query('SELECT * FROM shop_skladbot_product_sync')->fetchAll() as $state) {
        $states[(int)$state['product_id']] = $state;
    }
    $queue = array();
    foreach ($products as $product) {
        $id = (int)$product['id'];
        $state = $states[$id] ?? array();
        $error = null;
        try {
            $payload = $plugin->buildProductPayload($id);
            $hash = hash('sha256', json_encode($payload, JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR));
        } catch (Throwable $e) {
            $payload = null;
            $error = $e->getMessage();
            $hash = hash('sha256', 'invalid:' . $error);
        }
        if ($payload !== null && ($state['synced_hash'] ?? null) === $hash) {
            if (!empty($state['pending_hash']) || !empty($state['pending_edit_datetime'])) {
                $db->query('UPDATE shop_skladbot_product_sync SET pending_hash = NULL, pending_edit_datetime = NULL, attempts = 0, next_attempt = NULL, last_error = NULL, updated_at = ? WHERE product_id = ?', $now, $id);
            }
            continue;
        }
        if (($state['pending_hash'] ?? null) !== $hash) {
            $db->query('INSERT INTO shop_skladbot_product_sync (product_id, pending_hash, pending_edit_datetime, attempts, updated_at) VALUES (?, ?, ?, 0, ?) ON DUPLICATE KEY UPDATE pending_hash = VALUES(pending_hash), pending_edit_datetime = VALUES(pending_edit_datetime), attempts = 0, next_attempt = NULL, last_error = NULL, updated_at = VALUES(updated_at)', $id, $hash, $product['edit_datetime'], $now);
            $state['next_attempt'] = null;
            $state['attempts'] = 0;
        }
        if (!empty($state['next_attempt']) && $state['next_attempt'] > $now) {
            continue;
        }
        if ($error !== null) {
            skladbotSaveProductFailure($db, $id, $error);
            $stats['products_failed']++;
            skladbotLog("Product {$id} ERROR: {$error}");
            continue;
        }
        $queue[] = array('id' => $id, 'hash' => $hash, 'payload' => $payload, 'date' => $product['edit_datetime'], 'attempts' => (int)($state['attempts'] ?? 0));
    }
    usort($queue, function ($a, $b) {
        return ($a['attempts'] <=> $b['attempts']) ?: ($a['id'] <=> $b['id']);
    });
    // Keep each request within the configured batch size.
    $batch = array_slice($queue, 0, 100);
    if ($batch) {
        try {
            $result = $plugin->syncProducts(array_column($batch, 'payload'));
        } catch (Throwable $e) {
            $result = array('error' => $e->getMessage());
        }
        $results = array();
        foreach (($result['results'] ?? array()) as $item) {
            if (isset($item['id'])) {
                $results[$item['id']] = $item;
            }
        }
        foreach ($batch as $entry) {
            $id = $entry['id'];
            $item = $results[$entry['payload']['id']] ?? null;
            if (!isset($result['error']) && $item && in_array($item['status'] ?? '', array('created', 'updated', 'unchanged'), true)) {
                $db->query('UPDATE shop_skladbot_product_sync SET synced_hash = ?, synced_edit_datetime = ?, pending_hash = NULL, pending_edit_datetime = NULL, attempts = 0, next_attempt = NULL, last_error = NULL, updated_at = ? WHERE product_id = ? AND pending_hash = ?', $entry['hash'], $entry['date'], date('Y-m-d H:i:s'), $id, $entry['hash']);
                $stats['products_sent']++;
                skladbotLog("Product {$id} OK: " . json_encode($item, JSON_UNESCAPED_UNICODE));
            } else {
                $error = $result['error'] ?? ($item ? json_encode($item, JSON_UNESCAPED_UNICODE) : 'API response missing product result');
                skladbotSaveProductFailure($db, $id, $error);
                $stats['products_failed']++;
                skladbotLog("Product {$id} ERROR: {$error}");
            }
        }
    }

    // --------------------------------------------------
    // 3. Establish order synchronization start point
    // --------------------------------------------------

    $order_start = $db->query(
        "SELECT state_value
         FROM shop_skladbot_state
         WHERE state_key = 'orders_start_datetime'"
    )->fetchField();

    if (!$order_start) {
        $order_start = date('Y-m-d H:i:s', time() - 600);

        $db->query(
            'INSERT IGNORE INTO shop_skladbot_state
                (state_key, state_value, updated_at)
             VALUES (?, ?, ?)',
            'orders_start_datetime',
            $order_start,
            date('Y-m-d H:i:s')
        );
    }

    // --------------------------------------------------
    // 4. Process orders
    // --------------------------------------------------

    $orders = $db->query(
        "SELECT o.id
         FROM shop_order o
         LEFT JOIN shop_order_params op
            ON op.order_id = o.id
           AND op.name = 'skladbot_synced'
         LEFT JOIN shop_skladbot_order_sync s
            ON s.order_id = o.id
         WHERE o.create_datetime >= ?
           AND op.order_id IS NULL
           AND (
                s.order_id IS NULL
                OR s.next_attempt IS NULL
                OR s.next_attempt <= ?
           )
         ORDER BY o.id ASC
         LIMIT 5",
        $order_start,
        date('Y-m-d H:i:s')
    )->fetchAll();

    $order_params_model = new shopOrderParamsModel();

    foreach ($orders as $order_row) {
        $order_id = (int)$order_row['id'];

        try {
            $result = $plugin->syncOrder($order_id);

            if (!empty($result['success'])) {
                $order_params_model->set(
                    $order_id,
                    array('skladbot_synced' => '1')
                );

                $db->query(
                    'DELETE FROM shop_skladbot_order_sync WHERE order_id = ?',
                    $order_id
                );

                $stats['orders_sent']++;

                skladbotLog(
                    "Order {$order_id} OK: " .
                    json_encode(
                        ifset($result, 'data', array()),
                        JSON_UNESCAPED_UNICODE
                    )
                );
            } else {
                $error = ifset($result, 'error', 'Unknown order error');

                skladbotSaveOrderFailure($db, $order_id, $error);
                $stats['orders_failed']++;

                skladbotLog("Order {$order_id} ERROR: {$error}");
            }
        } catch (Exception $e) {
            skladbotSaveOrderFailure($db, $order_id, $e->getMessage());
            $stats['orders_failed']++;

            skladbotLog(
                "Order {$order_id} EXCEPTION: " . $e->getMessage()
            );
        }
    }

    skladbotLog(
        'Finished: ' .
        'products_sent=' . $stats['products_sent'] . ', ' .
        'products_skipped=' . $stats['products_skipped'] . ', ' .
        'products_failed=' . $stats['products_failed'] . ', ' .
        'orders_sent=' . $stats['orders_sent'] . ', ' .
        'orders_failed=' . $stats['orders_failed']
    );

} catch (Throwable $e) {
    if (ob_get_level()) {
        ob_end_clean();
    }

    skladbotLog('FATAL: ' . $e->getMessage());
}

flock($lock_handle, LOCK_UN);
fclose($lock_handle);
