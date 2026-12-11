<?php
class shopSkladbotPluginBackendSettingsAction extends waViewAction
{
    public function execute()
    {
        $plugin = wa('shop')->getPlugin('skladbot');
        $settings = $plugin->getSettings();

        $this->view->assign(array(
            'base_url'       => ifset($settings['base_url'], ''),
            'token'          => ifset($settings['token'], ''),
            'webhook_secret' => ifset($settings['webhook_secret'], ''),
            'webhook_url'    => ifset($settings['webhook_url'], ''),
        ));

        $this->setLayout(new shopBackendLayout());
    }
}
