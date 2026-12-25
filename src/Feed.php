<?php

/** A deal site's RSS feed. Only the title, date and link are read, never the article. */
class Feed
{
    public function __construct(private Http $http, private string $url) {}

    /** @return array<string, mixed> */
    public function answer(): array
    {
        // Some feeds contain stray control characters or a broken article, so what can be read is read.
        $text = preg_replace('/[\x00-\x08\x0B\x0C\x0E-\x1F]/', '', $this->http->get($this->url));
        $xml = @simplexml_load_string($text, options: LIBXML_NONET | LIBXML_RECOVER);
        if (! $xml || ! isset($xml->channel->item)) {
            throw new RuntimeException('No feed at '.parse_url($this->url, PHP_URL_HOST));
        }
        $deals = [];
        foreach ($xml->channel->item as $item) {
            $deals[] = ['title' => trim((string) $item->title), 'url' => strtok(trim((string) $item->link), '?'), 'published' => trim((string) $item->pubDate)];
        }

        return ['deals' => array_slice($deals, 0, 60)];
    }
}
