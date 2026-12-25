<?php

/** One request at a time per host, with a pause in between. */
class Http
{
    public int $pause = 3000;

    public int $asked = 0;

    /** @var array<string, float> */
    private array $last = [];

    /** @param list<string> $headers */
    public function get(string $url, array $headers = []): string
    {
        return $this->paced($url, null, $headers);
    }

    /** @param list<string> $headers */
    public function post(string $url, string $body, array $headers = []): string
    {
        return $this->paced($url, $body, $headers);
    }

    /** @param list<string> $headers */
    private function paced(string $url, ?string $body, array $headers): string
    {
        $host = parse_url($url, PHP_URL_HOST);
        $wait = ($this->last[$host] ?? 0) + $this->pause / 1000 - microtime(true);
        if ($wait > 0) {
            usleep((int) ($wait * 1e6));
        }
        $this->asked++;
        try {
            [$status, $text, $after] = $this->request($url, $body, $headers);
        } finally {
            $this->last[$host] = microtime(true);
        }
        if (in_array($status, [401, 403, 429, 503], true)) {
            throw new SlowDown($status === 429 || $status === 503 ? max($after, 600) : 21600, "$host answered $status");
        }
        if ($status !== 200) {
            throw new RuntimeException("$host answered $status");
        }

        return $text;
    }

    /** @param list<string> $headers @return array{int, string, int} */
    public function request(string $url, ?string $body, array $headers): array
    {
        $after = 0;
        $c = curl_init($url);
        curl_setopt_array($c, [
            CURLOPT_RETURNTRANSFER => true, CURLOPT_TIMEOUT => 45, CURLOPT_CONNECTTIMEOUT => 10, CURLOPT_FOLLOWLOCATION => $body === null, CURLOPT_MAXREDIRS => 3,
            CURLOPT_PROTOCOLS_STR => 'https,http', CURLOPT_ENCODING => '', CURLOPT_USERAGENT => 'Naulo/1.0 (private flight site)', CURLOPT_HTTPHEADER => $headers,
            CURLOPT_HEADERFUNCTION => function ($c, $line) use (&$after) {
                if (preg_match('/^retry-after:\s*(\d+)/i', $line, $m)) {
                    $after = (int) $m[1];
                }

                return strlen($line);
            },
        ] + ($body === null ? [] : [CURLOPT_POST => true, CURLOPT_POSTFIELDS => $body]));
        $text = curl_exec($c);
        if ($text === false) {
            throw new RuntimeException(curl_error($c));
        }

        return [curl_getinfo($c, CURLINFO_RESPONSE_CODE), $text, $after];
    }
}
