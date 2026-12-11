<?php
class shopSkladbotPluginBackendSyncAllController extends waJsonController
{
    public function execute()
    {
        $product_id = waRequest::post('product_id', 0, waRequest::TYPE_INT);

        $plugin = wa('shop')->getPlugin('skladbot');

        if ($product_id) {
            // Если передан конкретный ID — синхронизируем только его
            $plugin->syncProduct($product_id);
            $this->response = array('message' => "Товар {$product_id} синхронизирован");
        } else {
            // Если ID нет — синхронизируем все (для кнопки)
            $product_model = new shopProductModel();
            $products = $product_model->where("status = 1")->fetchAll();
            $count = 0;
            foreach ($products as $product) {
                $plugin->syncProduct($product['id']);
                $count++;
            }
            $this->response = array('message' => "Синхронизировано товаров: {$count}");
        }
    }
}
