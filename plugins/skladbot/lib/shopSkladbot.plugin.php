<?php
class shopSkladbotPlugin extends shopPlugin
{
    public function backendMenu()
    {
        return array(
            'core_li' => '<li><a href="?plugin=skladbot&module=backend&action=settings">Skladbot</a></li>',
        );
    }

    public function backendProdContent()
    {
        $script = <<<HTML
<script>
$(document).ready(function() {
    $(document).on('click', '.js-product-save', function() {
        setTimeout(function() {
            var matches = window.location.pathname.match(/products\/(\d+)/);
            if (matches && matches[1]) {
                var pid = matches[1];
                $.post('?plugin=skladbot&module=backend&action=syncAll', {product_id: pid}, function(r) {
                    console.log('Skladbot sync result:', r);
                });
            }
        }, 1000);
    });
});
$(document).ajaxSuccess(function(event, xhr, settings) {
    if (settings.url && settings.url.indexOf('shop/?action=save') !== -1 && xhr.responseJSON && xhr.responseJSON.data && xhr.responseJSON.data.id) {
        var orderId = xhr.responseJSON.data.id;
        $.post('?plugin=skladbot&module=backend&action=syncOrder', { order_id: orderId });
    }
    if (settings.url && settings.url.indexOf('shop/?action=delete') !== -1 && xhr.responseJSON && xhr.responseJSON.data && xhr.responseJSON.data.id) {
        var orderId = xhr.responseJSON.data.id;
        $.post('?plugin=skladbot&module=backend&action=cancelOrder', { order_id: orderId });
    }
});
</script>
HTML;
        return array(
            'bottom' => $script,
        );
    }

    public function syncProduct($product_id)
    {
        $product_model = new shopProductModel();
        $product = $product_model->getById($product_id);
        if (!$product) return;

        $barcode = '';

        $feature_model = new shopProductFeaturesModel();
        $features = $feature_model->getByField('product_id', $product_id, true);

        foreach ($features as $f) {
            if ($f['feature_id'] == 'shtrikh_kod' && !empty($f['value'])) {
                $barcode = $f['value'];
                break;
            }
        }

        $skus_model = new shopProductSkusModel();
        $skus = $skus_model->getByField('product_id', $product_id, 'id');

        if (empty($barcode) && !empty($skus)) {
            $first_sku = reset($skus);
            $barcode = $first_sku['sku'];
        }

        if (empty($barcode)) {
            waLog::log("Товар {$product_id} пропущен: нет штрихкода.", 'skladbot.log');
            return;
        }

        $products_to_send = array();

        foreach ($skus as $sku) {
            $products_to_send[] = array(
                'id'       => 'PROD-' . $product_id,
                'barcode'  => (string)$barcode,
                'name'     => $product['name'],
                'price'    => (float)$sku['price'],
                'archived' => $product['status'] == 0,
            );
            break;
        }

        if (empty($products_to_send)) return;

        $api = new shopSkladbotApi();
        $result = $api->postProducts($products_to_send);

        $log = "=== Синхронизация товара ID: {$product_id} ===\n";
        $log .= "Штрихкод: {$barcode}\n";
        $log .= "JSON: " . json_encode($products_to_send, JSON_UNESCAPED_UNICODE) . "\n";
        $log .= "Ответ: " . json_encode($result, JSON_UNESCAPED_UNICODE) . "\n\n";
        waLog::log($log, 'skladbot.log');
    }

    public function syncOrder($order_id)
    {
        $order_model = new shopOrderModel();
        $order = $order_model->getById($order_id);
        if (!$order) return;

        $items_model = new shopOrderItemsModel();
        $items = $items_model->getByField('order_id', $order_id, true);

        $items_to_send = array();
        foreach ($items as $item) {
            $sku_model = new shopProductSkusModel();
            $sku = $sku_model->getById($item['sku_id']);

            $barcode = '';
            if ($sku) {
                $barcode = $sku['sku'];
            }

            $items_to_send[] = array(
                'product_id' => 'PROD-' . $item['product_id'],
                'barcode'    => (string)$barcode,
                'quantity'   => (int)$item['quantity'],
                'price'      => (float)$item['price'],
            );
        }

        $customer_name = 'Покупатель';
        $customer_phone = '';
        if ($order['contact_id']) {
            $contact = new waContact($order['contact_id']);
            $customer_name = $contact->getName();
            $customer_phone = $contact->get('phone', 'default');
        }

        $order_data = array(
            'id'         => (string)$order_id,
            'number'     => (string)$order_id,
            'created_at' => date('c', strtotime($order['create_datetime'])),
            'customer'   => array(
                'name'  => $customer_name,
                'phone' => $customer_phone,
            ),
            'delivery'   => array(
                'service' => 'pickup',
            ),
            'payment'    => array(
                'total' => (float)$order['total'],
                'paid'  => false,
            ),
            'items'      => $items_to_send,
        );

        $api = new shopSkladbotApi();
        $result = $api->request('POST', '/orders', $order_data);

        $log = "=== Отправка заказа ID: {$order_id} ===\n";
        $log .= "JSON: " . json_encode($order_data, JSON_UNESCAPED_UNICODE) . "\n";
        $log .= "Ответ: " . json_encode($result, JSON_UNESCAPED_UNICODE) . "\n\n";
        waLog::log($log, 'skladbot.log');
    }

    public function cancelOrder($order_id)
    {
        $api = new shopSkladbotApi();
        $result = $api->request('POST', '/orders/' . $order_id . '/cancel', array(
            'reason' => 'Отменён магазином'
        ));

        $log = "=== Отмена заказа ID: {$order_id} ===\n";
        $log .= "Ответ: " . json_encode($result, JSON_UNESCAPED_UNICODE) . "\n\n";
        waLog::log($log, 'skladbot.log');
    }
}
