<?php
class shopSkladbotPluginBackendPingController extends waJsonController
{
    public function execute()
    {
        $plugin = wa('shop')->getPlugin('skladbot');
        $plugin->saveSettings(array(
            'base_url'       => waRequest::post('base_url', '', waRequest::TYPE_STRING_TRIM),
            'token'          => waRequest::post('token', '', waRequest::TYPE_STRING_TRIM),
            'webhook_secret' => waRequest::post('webhook_secret', '', waRequest::TYPE_STRING_TRIM),
            'webhook_url'    => waRequest::post('webhook_url', '', waRequest::TYPE_STRING_TRIM),
        ));

        $api = new shopSkladbotApi();
        $result = $api->ping();

        if (isset($result['error'])) {
            // Вот тут важно: используем $this->errors, а не $this->response
            $this->errors = $result['error'];
        } else {
            $this->response = $result;
        }
    }
}
