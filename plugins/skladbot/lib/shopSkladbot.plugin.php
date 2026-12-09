<?php
class shopSkladbotPlugin extends shopPlugin
{
    public function backendMenu()
    {
        return array(
            'core_li' => '<li><a href="?action=plugins#/skladbot/">Skladbot</a></li>',
        );
    }
}
