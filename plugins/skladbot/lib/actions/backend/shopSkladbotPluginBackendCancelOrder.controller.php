<?php
class shopSkladbotPluginBackendCancelOrderController extends waJsonController
{
    public function execute()
    {
        $order_id = waRequest::post('order_id', 0, waRequest::TYPE_INT);
        if ($order_id) {
            $plugin = wa('shop')->getPlugin('skladbot');
            $plugin->cancelOrder($order_id);
            $this->response = array('status' => 'ok');
        } else {
            $this->errors = 'Не передан ID заказа';
        }
    }
}
