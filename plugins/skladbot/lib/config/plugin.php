<?php
return array(
    'id'          => 'skladbot',
    'name'        => 'Skladbot',
    'description' => 'Интеграция с фулфилмент-складом Skladbot',
    'version'     => '1.0.0',
    'vendor'      => 'custom',
    'img'         => 'img/skladbot.png',
    'rights'      => true,
    'settings'    => true,
    'handlers'    => array(
        'backend_menu' => 'backendMenu',
    ),
    'cli' => array(
        'sync' => 'shopSkladbotPluginSyncCli',
    ),
);
