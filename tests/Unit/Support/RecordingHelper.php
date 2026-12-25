<?php

namespace EcAuthLogin2\Tests\Unit\Support;

/**
 * 通信と設定の読み込みだけを差し替えたヘルパー。送った内容を記録する。
 */
class RecordingHelper extends \SC_Helper_EcAuthLogin2
{
    /** @var array<string, string> */
    public $config = array(
        'client_id' => 'admin-id',
        'client_secret' => 'admin-secret',
        'front_client_id' => 'front-id',
        'front_client_secret' => 'front-secret',
        'ecauth_base_url' => 'https://shop.ec-auth.io',
    );

    /** @var array<int, array<string, string|null>> */
    public $requests = array();

    /** @var int */
    public $responseStatus = 200;

    /** @var string */
    public $responseBody = '{"ok":true}';

    public function getConfig()
    {
        return $this->config;
    }

    protected function httpRequest($method, $url, array $headers, $body, &$statusCode)
    {
        $this->requests[] = array('method' => $method, 'url' => $url, 'body' => $body);
        $statusCode = $this->responseStatus;

        return $this->responseBody;
    }
}
