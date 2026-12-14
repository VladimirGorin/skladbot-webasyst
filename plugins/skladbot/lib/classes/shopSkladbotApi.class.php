<?php
class shopSkladbotApi
{
    protected $base_url;
    protected $token;

    public function __construct()
    {
        $plugin = wa('shop')->getPlugin('skladbot');
        $settings = $plugin->getSettings();
        $this->base_url = rtrim(ifset($settings['base_url'], ''), '/');
        $this->token = ifset($settings['token'], '');
    }

    public function ping()
    {
        return $this->request('GET', '/ping');
    }

    public function postProducts($products)
    {
        return $this->request('POST', '/products', array('products' => $products));
    }

    public function request($method, $endpoint, $data = null)
    {
        if (empty($this->base_url) || empty($this->token)) {
            return array('error' => 'Не задан base_url или token');
        }

        $url = $this->base_url . $endpoint;
        $ch = curl_init($url);

        $headers = array(
            'Authorization: Bearer ' . $this->token,
            'Accept: application/json',
        );

        if ($data !== null) {
            $json = json_encode($data, JSON_UNESCAPED_UNICODE);
            curl_setopt($ch, CURLOPT_POSTFIELDS, $json);
            $headers[] = 'Content-Type: application/json';
        }

        curl_setopt($ch, CURLOPT_CUSTOMREQUEST, $method);
        curl_setopt($ch, CURLOPT_HTTPHEADER, $headers);
        curl_setopt($ch, CURLOPT_RETURNTRANSFER, true);
        curl_setopt($ch, CURLOPT_TIMEOUT, 15);

        $response = curl_exec($ch);
        $http_code = curl_getinfo($ch, CURLINFO_HTTP_CODE);
        $error = curl_error($ch);
        curl_close($ch);

        if ($error)
            return array('error' => 'Network: ' . $error);

        $result = json_decode($response, true);
        if ($http_code >= 400) {
            $details = is_array($result)
                ? json_encode($result, JSON_UNESCAPED_UNICODE)
                : (string) $response;

            return array(
                'error' => "HTTP {$http_code}: {$details}",
            );
        }
        return $result;
    }
}
