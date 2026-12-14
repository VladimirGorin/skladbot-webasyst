<?php

class shopSkladbotPlugin extends shopPlugin
{
    public function backendMenu()
    {
        return array(
            'core_li' => '<li><a href="?plugin=skladbot&module=backend&action=settings">Skladbot</a></li>',
        );
    }

    public function buildProductPayload($product_id)
    {
        $db = new waModel();
        $product = $db->query('SELECT id, name, status FROM shop_product WHERE id = ?', $product_id)->fetchAssoc();
        if (!$product) {
            throw new RuntimeException('Product not found');
        }
        $sku = $db->query('SELECT sku, price FROM shop_product_skus WHERE product_id = ? ORDER BY id ASC LIMIT 1', $product_id)->fetchAssoc();
        if (!$sku || trim((string)$sku['sku']) === '') {
            throw new RuntimeException('Product has no SKU barcode');
        }
        return array(
            'id' => 'PROD-' . $product_id,
            'barcode' => trim((string)$sku['sku']),
            'name' => (string)$product['name'],
            'price' => (float)$sku['price'],
            'archived' => ((int)$product['status'] !== 1),
        );
    }

    public function syncProducts($products)
    {
        $api = new shopSkladbotApi();
        return $api->postProducts(array_values($products));
    }

    public function syncProduct($product_id)
    {
        try {
            $payload = $this->buildProductPayload($product_id);
            $result = $this->syncProducts(array($payload));
            foreach (($result['results'] ?? array()) as $item) {
                if (($item['id'] ?? '') === $payload['id'] && in_array($item['status'] ?? '', array('created', 'updated', 'unchanged'), true)) {
                    return array('success' => true, 'data' => $result);
                }
            }
            return array('success' => false, 'error' => $result['error'] ?? json_encode($result, JSON_UNESCAPED_UNICODE), 'data' => $result);
        } catch (Throwable $e) {
            return array('success' => false, 'error' => $e->getMessage());
        }
    }

    public function syncOrder($order_id)
    {
        $order_model = new shopOrderModel();
        $order = $order_model->getById($order_id);

        if (!$order) {
            return array(
                'success' => false,
                'error' => 'Order not found',
            );
        }

        $items_model = new shopOrderItemsModel();
        $items = $items_model->getByField('order_id', $order_id, true);

        $items_to_send = array();

        foreach ($items as $item) {
            $sku_model = new shopProductSkusModel();
            $sku = $sku_model->getById($item['sku_id']);

            $barcode = $sku ? trim((string)$sku['sku']) : '';

            $items_to_send[] = array(
                'product_id' => 'PROD-' . $item['product_id'],
                'barcode'    => $barcode,
                'quantity'   => (int)$item['quantity'],
                'price'      => (float)$item['price'],
            );
        }

        if (empty($items_to_send)) {
            return array(
                'success' => false,
                'error' => 'Order has no items',
            );
        }

        $customer_name = 'Покупатель';
        $customer_phone = '';

        if (!empty($order['contact_id'])) {
            $contact = new waContact($order['contact_id']);
            $customer_name = $contact->getName();
            $customer_phone = $contact->get('phone', 'default');
        }

        $order_data = array(
            'id'         => (string)$order_id,
            'number'     => (string)$order_id,
            'created_at' => date('c', strtotime($order['create_datetime'])),
            'customer'   => array(
                'name' => $customer_name,
                'phone' => $customer_phone,
            ),
            'delivery' => array(
                'service' => 'pickup',
            ),
            'payment' => array(
                'total' => (float)$order['total'],
                'paid' => false,
            ),
            'items' => $items_to_send,
        );

        $api = new shopSkladbotApi();
        $result = $api->request('POST', '/orders', $order_data);

        if (!is_array($result) || isset($result['error'])) {
            return array(
                'success' => false,
                'error' => isset($result['error'])
                    ? $result['error']
                    : 'Invalid API response',
                'data' => $result,
            );
        }

        if (empty($result['created']) && empty($result['data'])) {
            return array(
                'success' => false,
                'error' => 'API did not confirm order creation',
                'data' => $result,
            );
        }

        return array(
            'success' => true,
            'data' => $result,
        );
    }

    public function cancelOrder($order_id)
    {
        $api = new shopSkladbotApi();

        $result = $api->request(
            'POST',
            '/orders/' . $order_id . '/cancel',
            array(
                'reason' => 'Отменён магазином',
            )
        );

        waLog::log(
            "Cancel order {$order_id}: " .
            json_encode($result, JSON_UNESCAPED_UNICODE),
            'skladbot.log'
        );

        return $result;
    }
}
