<?php

namespace EcAuthLogin2\Tests\Unit\Support;

/**
 * API のパスごとに応答を決められるヘルパー。ID トークンは値をそのまま subject として扱う。
 */
class PasskeyHelper extends RecordingHelper
{
    /** @var array<string, array{0: int, 1: array}> */
    public $responses = array();

    public function extractSubFromIdToken($purpose, $idToken)
    {
        return $purpose === self::CLIENT_FRONT ? $idToken : null;
    }

    protected function httpRequest($method, $url, array $headers, $body, &$statusCode)
    {
        $path = (string) parse_url($url, PHP_URL_PATH);
        list($this->responseStatus, $data) = isset($this->responses[$path]) ? $this->responses[$path] : array(200, array());
        $this->responseBody = (string) json_encode($data);

        return parent::httpRequest($method, $url, $headers, $body, $statusCode);
    }

    protected function logSafely($message, $context)
    {
    }

    /**
     * @param string $path
     * @return array|null 最後に送った JSON
     */
    public function lastBody($path)
    {
        foreach (array_reverse($this->requests) as $request) {
            if (parse_url((string) $request['url'], PHP_URL_PATH) === $path) {
                return json_decode((string) $request['body'], true);
            }
        }

        return null;
    }
}
