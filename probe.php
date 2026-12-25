<?php
require __DIR__.'/src/autoload.php';
$http = new Http; $http->pause = 6000;
$day = gmdate('Y-m-d', time() + 20 * 86400);
$try = function ($name, $f) { try { echo "$name: ".$f()."\n"; } catch (Throwable $e) { echo "$name: ".get_class($e).' '.$e->getMessage()."\n"; } };
foreach (['ATH', 'SKG', 'HER'] as $from) {
    $try("kiwi $from", fn () => count((new Kiwi($http))->answer('explore', ['from' => $from, 'date' => $day, 'pages' => 1])['fares']).' fares');
}
foreach (['https://www.fly4free.com/feed/', 'https://travelfree.info/feed/', 'https://travel-dealz.com/feed/', 'https://www.airnews.gr/feed/'] as $u) {
    $try(parse_url($u, PHP_URL_HOST), fn () => count((new Feed($http, $u))->answer()['deals']).' deals');
}
$try('wikipedia', fn () => strlen($http->get('https://en.wikipedia.org/w/api.php?action=query&format=json&titles=Athens&prop=pageimages')).' bytes');
