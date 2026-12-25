<?php

require __DIR__.'/../src/autoload.php';

/** Answers from a file instead of the network. */
class FakeHttp extends Http
{
    /** @var list<string> */
    public array $sent = [];

    /** @param list<string> $answers */
    public function __construct(private array $answers) {}

    public function get(string $url, array $headers = []): string
    {
        $this->sent[] = $url;

        return array_shift($this->answers);
    }

    public function post(string $url, string $body, array $headers = []): string
    {
        $this->sent[] = $body;

        return array_shift($this->answers);
    }
}

function same(mixed $want, mixed $got, string $what): void
{
    if ($want !== $got) {
        echo "FAILED $what\n  want ".json_encode($want)."\n  got  ".json_encode($got)."\n";
        exit(1);
    }
    echo "ok     $what\n";
}

function itinerary(string $to, float $price, string $cabin = 'Economy', ?string $back = null): array
{
    $leg = fn ($a, $b, $day) => ['from' => $a, 'to' => $b, 'departureTime' => "{$day}T08:00:00", 'arrivalTime' => "{$day}T10:05:00", 'durationSeconds' => 7500, 'stops' => 0, 'segments' => [
        ['from' => $a, 'to' => $b, 'fromCity' => "$a city", 'toCity' => "$b city", 'departureTime' => "{$day}T08:00:00", 'arrivalTime' => "{$day}T10:05:00", 'carrier' => 'A3', 'carrierName' => 'Aegean', 'flightNumber' => 'A3650', 'cabinClass' => $cabin]]];

    return ['price' => $price, 'bookingUrl' => 'https://kiwi.com/u/x', 'baggage' => ['cabinBag' => 0, 'checkedBag' => 0], 'outbound' => $leg('ATH', $to, '2027-02-01')] + ($back ? ['inbound' => $leg($to, 'ATH', $back)] : []);
}

$kiwi = fn (array ...$pages) => array_map(fn ($p) => "event: message\ndata: ".json_encode(['result' => ['content' => [['text' => json_encode(['resultsCount' => count($p), 'itineraries' => $p])]]]])."\n\n", $pages);

$http = new FakeHttp($kiwi(array_fill(0, 15, itinerary('FCO', 40)), [itinerary('LHR', 90)]));
$got = (new Kiwi($http))->answer('explore', ['from' => 'ATH', 'date' => '2027-02-01', 'pages' => 3]);
same(16, count($got['fares']), 'explore reads the next page and stops at a short one');
same(40, json_decode($http->sent[1], true)['params']['arguments']['price_from'], 'the next page starts at the last price');
same('01/02/2027', json_decode($http->sent[0], true)['params']['arguments']['departureDate'], 'dates are written their way');
same(['date' => '2027-02-01', 'to' => 'FCO', 'minutes' => 125], ['date' => $got['fares'][0]['date'], 'to' => $got['fares'][0]['to'], 'minutes' => $got['fares'][0]['minutes']], 'a fare');
same('FCO city', $got['places']['FCO'], 'city names');

$got = (new Kiwi(new FakeHttp($kiwi([itinerary('LHR', 90), itinerary('LHR', 400, 'Business')]))))->answer('route', ['from' => 'ATH', 'to' => 'LHR', 'date' => '2027-02-01', 'until' => '2027-02-03', 'cabin' => 'business']);
same([400], array_map(intval(...), array_column($got['fares'], 'price')), 'business means business on every flight');

$got = (new Kiwi(new FakeHttp($kiwi([itinerary('FCO', 80, 'Economy', '2027-02-04')]))))->answer('getaway', ['from' => 'ATH', 'date' => '2027-02-01', 'nights' => [2, 4]]);
same('2027-02-04', $got['getaways'][0]['back'], 'a weekend');
$http = new FakeHttp($kiwi([itinerary('FCO', 80, 'Economy', '2027-02-04')]));
(new Kiwi($http))->answer('getaway', ['from' => 'ATH', 'to' => 'FCO', 'date' => '2027-02-01', 'nights' => [3, 3]]);
$asked = json_decode($http->sent[0], true)['params']['arguments'];
same(['FCO', false], [$asked['flyTo'], isset($asked['one_for_city'])], 'there and back to one place');

$http = new FakeHttp($kiwi([itinerary('FCO', 24)]));
$got = (new Kiwi($http))->answer('steal', ['from' => 'ATH', 'to' => 'anywhere', 'date' => '2027-10-01', 'until' => '2027-10-31', 'max' => 35]);
$asked = json_decode($http->sent[0], true)['params']['arguments'];
same([24, '31/10/2027', 35, true], [(int) $got['fares'][0]['price'], $asked['departureDateTo'], $asked['price_to'], $asked['one_for_city']], 'the lowest fares of a month');

$got = (new Feed(new FakeHttp(["<rss><channel><item><title>Rome \x0B €20</title><link>https://a.b/x?utm=1</link><pubDate>Thu, 24 Dec 2026 10:00:00 +0000</pubDate></item></channel></rss>"]), 'https://a.b/feed'))->answer();
same('https://a.b/x', $got['deals'][0]['url'], 'a feed with a broken character');

$got = (new Aviasales(new FakeHttp([json_encode(['data' => [['origin_airport' => 'ATH', 'destination_airport' => 'FCO', 'departure_at' => '2027-02-02T08:00:00+02:00', 'price' => 41, 'link' => '/search/x', 'transfers' => 0, 'airline' => 'A3'], ['origin_airport' => 'ATH', 'destination_airport' => 'FCO', 'departure_at' => '2027-02-20T08:00:00+02:00', 'price' => 30, 'link' => '/search/y', 'transfers' => 0, 'airline' => 'A3']]])]), 'token'))->answer('route', ['from' => 'ATH', 'to' => 'FCO', 'date' => '2027-02-01', 'until' => '2027-02-05']);
same([41], array_column($got['fares'], 'price'), 'only the days that were asked');

/** Says no with a status, and counts how often it was asked. */
class RefusingHttp extends Http
{
    public int $pause = 0;

    public function __construct(private int $status, private int $after = 0) {}

    public function request(string $url, ?string $body, array $headers): array
    {
        return [$this->status, 'no', $this->after];
    }
}

$refusal = function (int $status, int $after = 0): array {
    $http = new RefusingHttp($status, $after);
    try {
        (new Kiwi($http))->answer('explore', ['from' => 'ATH', 'date' => '2027-02-01', 'pages' => 3]);
    } catch (SlowDown $e) {
        return [$http->asked, $e->seconds];
    }

    return [$http->asked, null];
};
same([[1, 600], [1, 3600], [1, 21600]], [$refusal(429), $refusal(429, 3600), $refusal(403)], 'the first refusal ends the questions');

$rest = new Rest;
same([true, 600, false, true], [$rest->over('kiwi'), $rest->refused('kiwi', 600), $rest->over('kiwi'), $rest->over('ignav')], 'only the source that refused rests');
same([1200, 2400, 4800, 9600, 19200, 21600, 21600], array_map(fn () => $rest->refused('kiwi', 600), range(1, 7)), 'each refusal in a row doubles the rest, up to six hours');
same(90000, $rest->refused('kiwi', 90000), 'never shorter than the source asked for');
$rest->answered('kiwi');
same(600, $rest->refused('kiwi', 600), 'an answer starts the count again');
