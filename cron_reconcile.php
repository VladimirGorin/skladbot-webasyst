<?php
if (PHP_SAPI !== 'cli') {
    http_response_code(403);
    exit;
}
error_reporting(E_ALL & ~E_DEPRECATED);
ini_set('display_errors', '0');
$apply = in_array('--apply', $argv, true);
$log = __DIR__ . '/wa-log/cron_reconcile.log';
function recLog($message)
{
    global $log;
    $line = '[' . date('Y-m-d H:i:s') . '] ' . $message . PHP_EOL;
    file_put_contents($log, $line, FILE_APPEND | LOCK_EX);
    echo $line;
}
$lock = fopen(__DIR__ . '/wa-log/cron_reconcile.lock', 'c');
if (!$lock || !flock($lock, LOCK_EX | LOCK_NB))
    exit(1);
function recGet($api, $endpoint)
{
    $r = $api->request('GET', $endpoint);
    if (!is_array($r) || isset($r['error']) || !isset($r['data']) || !is_array($r['data'])) {
        throw new RuntimeException('Invalid API response: ' . $endpoint);
    }
    return $r;
}
try {
    require_once __DIR__ . '/wa.php';
    wa('shop');
    $plugin = wa('shop')->getPlugin('skladbot');
    $api = new shopSkladbotApi();
    $db = new waModel();
    recLog($apply ? 'START APPLY' : 'START DRY RUN');
    // Snapshot before HTTP requests to detect concurrent local changes.
    $stocks = [];
    $byBarcode = [];
    foreach ($db->query('SELECT s.id AS sku_id,s.product_id,s.sku,t.count FROM shop_product_skus s JOIN shop_product_stocks t ON t.sku_id=s.id AND t.stock_id=1')->fetchAll() as $row) {
        $stocks['PROD-' . $row['product_id']][$row['sku']][] = $row;
    }
    foreach ($db->query("SELECT DISTINCT s.id AS sku_id,s.product_id,s.sku,t.count,v.value AS barcode FROM shop_product_features pf JOIN shop_feature f ON f.id=pf.feature_id JOIN shop_feature_values_varchar v ON v.id=pf.feature_value_id AND v.feature_id=f.id JOIN shop_product_skus s ON s.product_id=pf.product_id AND (pf.sku_id IS NULL OR pf.sku_id=0 OR pf.sku_id=s.id) LEFT JOIN shop_product_stocks t ON t.sku_id=s.id AND t.stock_id=1 WHERE f.code='shtrikh_kod' AND v.value<>''")->fetchAll() as $row) {
        $byBarcode[$row['barcode']][$row['sku_id']] = $row;
    }
    $orders = [];
    foreach ($db->query("SELECT o.id,o.state_id,p.value AS tracking FROM shop_order o JOIN shop_order_params m ON m.order_id=o.id AND m.name='skladbot_synced' LEFT JOIN shop_order_params p ON p.order_id=o.id AND p.name='tracking_number'")->fetchAll() as $row)
        $orders[(string) $row['id']] = $row;
    $start = time();
    $skuModel = new shopProductSkusModel();
    $stockApplied = 0;
    $orderApplied = 0;
    $deferred = 0;
    $orderDeferred = 0;
    $remoteBarcodeCounts = [];
    $state = $db->query("SELECT state_value FROM shop_skladbot_state WHERE state_key='last_orders_reconcile'")->fetchAssoc();
    $since = $state ? strtotime($state['state_value']) : $start - 86400;
    if ($since === false || $since > $start)
        throw new RuntimeException('Invalid checkpoint');
    $remoteStocks = recGet($api, '/stocks')['data'];
    foreach ($remoteStocks as $item) {
        $key = (string) ($item['barcode'] ?? '');
        $remoteBarcodeCounts[$key] = ($remoteBarcodeCounts[$key] ?? 0) + 1;
    }
    $remoteOrders = [];
    $cursor = null;
    $seen = [];
    do {
        $params = ['updated_since' => gmdate('c', $since - 300), 'limit' => 200];
        if ($cursor !== null)
            $params['cursor'] = $cursor;
        $page = recGet($api, '/orders?' . http_build_query($params, '', '&', PHP_QUERY_RFC3986));
        if (!array_key_exists('next_cursor', $page))
            throw new RuntimeException('Missing next_cursor');
        foreach ($page['data'] as $item)
            $remoteOrders[] = $item;
        $cursor = $page['next_cursor'];
        if ($cursor !== null) {
            if (!is_scalar($cursor) || isset($seen[(string) $cursor]))
                throw new RuntimeException('Invalid cursor');
            $seen[(string) $cursor] = true;
        }
    } while ($cursor !== null);
    $stockMatched = 0;
    $stockDiff = 0;
    $orderDiff = 0;
    $skipped = 0;
    foreach ($remoteStocks as $item) {
        $id = $item['product_id'] ?? '';
        $barcode = $item['barcode'] ?? '';
        $matches = [];
        if ($id !== '') {
            foreach ($stocks[$id][$barcode] ?? [] as $candidate)
                $matches[$candidate['sku_id']] = $candidate;
            foreach ($byBarcode[$barcode] ?? [] as $candidate) {
                if ('PROD-' . $candidate['product_id'] === $id)
                    $matches[$candidate['sku_id']] = $candidate;
            }
        } else {
            $matches = $byBarcode[$barcode] ?? [];
        }
        $matches = array_values($matches);
        $qty = $item['quantity'] ?? null;
        if (($remoteBarcodeCounts[$barcode] ?? 0) !== 1 || count($matches) !== 1 || !is_int($qty) || $qty < 0) {
            $skipped++;
            recLog('Stock skipped: ' . $id . ' / ' . $barcode);
            continue;
        }
        $row = $matches[0];
        $stockMatched++;
        $id = 'PROD-' . $row['product_id'];
        if ($row['count'] !== null && (float) $row['count'] === (float) $qty)
            continue;
        $stockDiff++;
        recLog('Stock ' . $id . ' / ' . $barcode . ': ' . ($row['count'] ?? 'NULL') . ' -> ' . $qty);
        if (!$apply)
            continue;
        $db->exec('START TRANSACTION');
        try {
            $pid = (int) $row['product_id'];
            $sid = (int) $row['sku_id'];
            $db->query('SELECT id FROM shop_product WHERE id=? FOR UPDATE', $pid)->fetchAssoc();
            $db->query('SELECT id FROM shop_product_skus WHERE product_id=? FOR UPDATE', $pid)->fetchAll();
            $locked = $db->query('SELECT stock_id,count FROM shop_product_stocks WHERE sku_id=? FOR UPDATE', $sid)->fetchAll('stock_id');
            $current = $locked[1]['count'] ?? null;
            $pending = $db->query("SELECT oi.order_id FROM shop_order_items oi JOIN shop_order o ON o.id=oi.order_id LEFT JOIN shop_order_params m ON m.order_id=o.id AND m.name='skladbot_synced' WHERE oi.product_id=? AND m.order_id IS NULL AND o.state_id NOT IN ('cancelled','deleted','completed') LIMIT 1", $pid)->fetchAssoc();
            if ($pending || $current === null || $row['count'] === null || (float) $current !== (float) $row['count']) {
                $db->exec('ROLLBACK');
                $deferred++;
                recLog('Stock deferred: ' . $id . ' (pending order or changed/missing stock)');
                continue;
            }
            if (!$skuModel->update($sid, ['stock' => [1 => $qty]]))
                throw new RuntimeException('SKU update failed');
            $after = $db->query('SELECT stock_id,count FROM shop_product_stocks WHERE sku_id=?', $sid)->fetchAll('stock_id');
            if (!isset($after[1]['count']) || (float) $after[1]['count'] !== (float) $qty)
                throw new RuntimeException('Stock verification failed');
            unset($locked[1], $after[1]);
            if ($locked != $after)
                throw new RuntimeException('Other stock changed');
            $db->exec('COMMIT');
            $stockApplied++;
            recLog('Stock applied: ' . $id);
        } catch (Throwable $e) {
            $db->exec('ROLLBACK');
            $deferred++;
            recLog('Stock error: ' . $id . ' ' . $e->getMessage());
        }

    }
    $map = ['new' => 'new', 'assembled' => 'processing', 'shipped' => 'completed', 'delivered' => 'completed', 'cancelled' => 'cancelled'];
    foreach ($remoteOrders as $item) {
        $id = (string) ($item['id'] ?? '');
        $status = $map[$item['status'] ?? ''] ?? null;
        if (!isset($orders[$id]) || $status === null) {
            if (isset($orders[$id]))
                $orderDeferred++;
            $skipped++;
            recLog('Order skipped: ' . $id);
            continue;
        }
        $row = $orders[$id];
        $tracking = $item['delivery']['tracking_number'] ?? null;
        if ($row['state_id'] === $status && ($tracking === null || (string) $tracking === (string) $row['tracking']))
            continue;
        $orderDiff++;
        recLog('Order ' . $id . ': ' . $row['state_id'] . ' -> ' . $status . '; tracking_changed=' . (int) ($tracking !== null && (string) $tracking !== (string) $row['tracking']));
        if (!$apply)
            continue;
        $db->exec('START TRANSACTION');
        try {
            $current = $db->query('SELECT state_id FROM shop_order WHERE id=? FOR UPDATE', (int) $id)->fetchAssoc();
            $params = $db->query("SELECT name,value FROM shop_order_params WHERE order_id=? AND name IN ('tracking_number','skladbot_synced') FOR UPDATE", (int) $id)->fetchAll('name');
            $rank = ['new' => 0, 'processing' => 1, 'completed' => 2];
            $old = $row['state_id'];
            $allowed = $old === $status || (isset($rank[$old], $rank[$status]) && $rank[$status] >= $rank[$old]) || ($status === 'cancelled' && in_array($old, ['new', 'processing'], true));
            if (!$current || $current['state_id'] !== $old || !isset($params['skladbot_synced']) || ($params['tracking_number']['value'] ?? null) !== $row['tracking'] || !$allowed) {
                $db->exec('ROLLBACK');
                $orderDeferred++;
                recLog('Order deferred: ' . $id);
                continue;
            }
            $db->query('UPDATE shop_order SET state_id=? WHERE id=?', $status, (int) $id);
            if (is_string($tracking) && $tracking !== '')
                $db->query("INSERT INTO shop_order_params (order_id,name,value) VALUES (?,'tracking_number',?) ON DUPLICATE KEY UPDATE value=VALUES(value)", (int) $id, $tracking);
            $db->exec('COMMIT');
            $orderApplied++;
            recLog('Order applied: ' . $id);
        } catch (Throwable $e) {
            $db->exec('ROLLBACK');
            $orderDeferred++;
            recLog('Order error: ' . $id . ' ' . $e->getMessage());
        }

    }
    recLog('Finished: stocks_received=' . count($remoteStocks) . ', orders_received=' . count($remoteOrders) . ', stocks_matched=' . $stockMatched . ', stock_diff=' . $stockDiff . ', order_diff=' . $orderDiff . ', skipped=' . $skipped);
    if ($apply) {
        if (!$orderDeferred)
            $db->query("INSERT INTO shop_skladbot_state (state_key,state_value,updated_at) VALUES ('last_orders_reconcile',?,?) ON DUPLICATE KEY UPDATE state_value=VALUES(state_value),updated_at=VALUES(updated_at)", gmdate('c', $start), date('Y-m-d H:i:s'));
        recLog('Applied: stocks=' . $stockApplied . ', orders=' . $orderApplied . ', stocks_deferred=' . $deferred . ', orders_deferred=' . $orderDeferred);
        if ($deferred || $orderDeferred)
            exit(1);
    }
} catch (Throwable $e) {
    recLog('ERROR: ' . $e->getMessage());
    exit(1);
}
