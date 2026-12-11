<?php
return array(
    'id'          => 'skladbot',
    'name'        => 'Skladbot',
    'description' => 'Интеграция с фулфилмент-складом Skladbot: товары, заказы, остатки, вебхуки.',
    'version'     => '0.1.0',
    'vendor'      => 'custom',
    'img'         => 'img/skladbot.png',
    'rights'      => true,
    'settings'    => true,
    'handlers'    => array(
        'backend_menu'         => 'backendMenu',
        'backend_prod_content' => 'backendProdContent',
    ),
);
