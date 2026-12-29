<?php

/*
 * Asks the site what to look up, asks the sources, and delivers the answers by signed webhook.
 *
 *   php courier.php batch   the questions of a whole hour, delivered together so the site can sleep meanwhile
 *   php courier.php photos  city pictures the site has no copy of yet
 *   php courier.php now     what people are waiting for, each answer at once, until nobody has asked for a while
 */

require __DIR__.'/src/autoload.php';

const MINUTES = 50;     // of asking in a batch; the next one starts within the hour
const SPARE = 60;       // questions an hour left for people who wait
const TOGETHER = 60;    // answers in one delivery
const MANY = 1500;      // fares after which a delivery is full, so the site can store it in time
const IDLE = 75;        // seconds without a question before "now" ends
const LONGEST = 600;    // seconds "now" lasts at most

$site = rtrim((string) getenv('NAULO_URL'), '/');
$secret = (string) getenv('COLLECTOR_SECRET');
if (! $site || strlen($secret) < 32) {
    fwrite(STDERR, "Set NAULO_URL and COLLECTOR_SECRET (32 characters or more).\n");
    exit(1);
}
$http = new Http;
$only = (string) getenv('ONLY'); // one source alone, so a slow one does not take the time of another
$courier = new Courier($http, new Webhook($http, $site, $secret), array_filter([
    'fly4free' => new Feed($http, 'https://www.fly4free.com/feed/'),
    'travelfree' => new Feed($http, 'https://travelfree.info/feed/'),
    'traveldealz' => new Feed($http, 'https://travel-dealz.com/feed/'),
    'airnews' => new Feed($http, 'https://www.airnews.gr/feed/'),
    'aviasales' => getenv('AVIASALES_TOKEN') ? new Aviasales($http, getenv('AVIASALES_TOKEN')) : null,
    'ignav' => getenv('IGNAV_KEY') ? new Ignav($http, getenv('IGNAV_KEY')) : null,
    'kiwi' => new Kiwi($http),
], fn ($source, $key) => $source && (! $only || $key === $only), ARRAY_FILTER_USE_BOTH));
exit(match ($argv[1] ?? '') {
    'batch' => $courier->batch(time() + 60 * (int) (getenv('MINUTES') ?: MINUTES)),
    'now' => $courier->now(),
    'photos' => $courier->photos((int) (getenv('PHOTOS') ?: 150)),
    default => 1,
});
