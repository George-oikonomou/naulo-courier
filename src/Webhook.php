<?php

/** Signs what goes to the main site. */
class Webhook
{
    public function __construct(private Http $http, private string $site, private string $secret) {}

    /** @param array<string, mixed> $data @return array<string, mixed> */
    public function send(string $path, array $data): array
    {
        $body = json_encode($data, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES | JSON_INVALID_UTF8_SUBSTITUTE);
        $time = time();
        [$status, $text] = $this->http->request("$this->site/$path", $body, [
            'Content-Type: application/json', 'Accept: application/json', "X-Naulo-Time: $time",
            'X-Naulo-Signature: '.hash_hmac('sha256', "$time.$path.$body", $this->secret),
        ]);
        if ($status !== 200) {
            throw new RuntimeException("$path answered $status ".substr($text, 0, 200));
        }

        return json_decode($text, true, 64, JSON_THROW_ON_ERROR);
    }
}
