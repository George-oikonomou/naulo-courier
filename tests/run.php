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

$http = new FakeHttp($kiwi(array_fill(0, 15, itinerary('FCO', 24)), [itinerary('LHR', 90)]));
$got = (new Kiwi($http))->answer('everywhere', ['from' => 'JMK', 'to' => 'anywhere', 'date' => '2027-07-01', 'until' => '2027-07-31', 'pages' => 6]);
[$one, $two] = array_map(fn ($s) => json_decode($s, true)['params']['arguments'], $http->sent);
same([16, 24, '31/07/2027', true], [count($got['fares']), $two['price_from'], $one['departureDateTo'], $one['one_for_city']], 'a month of everywhere, page after page');

$http = new FakeHttp($kiwi([itinerary('FCO', 41)], [itinerary('FCO', 62)], [itinerary('FCO', 41)]));
$route = ['from' => 'ATH', 'to' => 'FCO', 'date' => '2027-02-01', 'until' => '2027-02-05', 'cabin' => 'economy'];
$kiwis = new Kiwi($http);
[$without, $with] = $kiwis->answer('route', $route + ['bag' => 'checked'])['fares'];
$plain = $kiwis->answer('route', $route)['fares'][0];
[$first, $asked, $then] = array_map(fn ($s) => json_decode($s, true)['params']['arguments'], $http->sent);
same([[0], [1], 'checked', false], [$asked['adults_hand_bags'], $asked['adults_hold_bags'], $with['bag'], isset($with['cabin_bags'])], 'a price with a bag in it says so');
same([41, false, false], [(int) $without['price'], isset($without['bag']), isset($first['adults_hold_bags'])], 'and the one without comes along');
same([false, false, 0], [isset($then['adults_hold_bags']), isset($plain['bag']), $plain['cabin_bags']], 'the next question is without one again');

$got = (new Feed(new FakeHttp(["<rss><channel><item><title>Rome \x0B €20</title><link>https://a.b/x?utm=1</link><pubDate>Thu, 24 Dec 2026 10:00:00 +0000</pubDate></item></channel></rss>"]), 'https://a.b/feed'))->answer();
same('https://a.b/x', $got['deals'][0]['url'], 'a feed with a broken character');

$got = (new Aviasales(new FakeHttp([json_encode(['data' => [['origin_airport' => 'ATH', 'destination_airport' => 'FCO', 'departure_at' => '2027-02-02T08:00:00+02:00', 'price' => 41, 'link' => '/search/x', 'transfers' => 0, 'airline' => 'A3'], ['origin_airport' => 'ATH', 'destination_airport' => 'FCO', 'departure_at' => '2027-02-20T08:00:00+02:00', 'price' => 30, 'link' => '/search/y', 'transfers' => 0, 'airline' => 'A3']]])]), 'token'))->answer('route', ['from' => 'ATH', 'to' => 'FCO', 'date' => '2027-02-01', 'until' => '2027-02-05']);
same([41], array_column($got['fares'], 'price'), 'only the days that were asked');

$link = '/search/ATH2101FCO1?t=W418005466001800604500001025ATHTIAFCO_04e5_4255&search_date=24122026';
$row = ['origin_airport' => 'ATH', 'destination_airport' => 'FCO', 'departure_at' => '2027-01-21T15:50:00+02:00', 'price' => 48, 'link' => $link, 'transfers' => 1, 'duration_to' => 185, 'airline' => 'W4'];
$days = ['from' => 'ATH', 'to' => 'FCO', 'date' => '2027-01-21', 'until' => '2027-01-21'];
$fare = fn (array $more) => (new Aviasales(new FakeHttp([json_encode(['data' => [$more + $row]])]), 'token'))->answer('route', $days)['fares'][0];
$got = $fare([]);
same(['2026-12-24', '2027-01-22T07:55:00', 1025], [$got['seen'], $got['arrives'], $got['minutes']], 'a stop counts with its wait, and a price has the day it was found');
same([null, 185], [$fare(['link' => '/search/x'])['minutes'], $fare(['link' => '/search/x', 'transfers' => 0])['minutes']], 'without the link only a direct flight has a time');

$http = new FakeHttp(array_fill(0, 3, json_encode(['data' => [['link' => str_replace('24122026', '01122026', $link)] + $row, ['destination_airport' => 'LHR', 'link' => str_replace('24122026', gmdate('dmY'), $link)] + $row]])));
$sales = new Aviasales($http, 'token');
$got = $sales->answer('everywhere', ['from' => 'ATH', 'date' => '2027-01-01', 'until' => '2027-01-31'])['fares'];
$sales->answer('everywhere', ['to' => 'ATH', 'date' => '2027-01-21', 'until' => '2027-01-21']);
$query = function (string $url) { parse_str(parse_url($url, PHP_URL_QUERY), $q); return [$q['origin'] ?? null, $q['destination'] ?? null, $q['departure_at'], $q['unique']]; };
same([['ATH', null, '2027-01', 'true'], [null, 'ATH', '2027-01-21', 'true']], array_map($query, $http->sent), 'every place in one question');
same(['LHR'], array_column($got, 'to'), 'prices too old to show are left out');

$leg = ['marketing_carrier_code' => 'A3', 'marketing_carrier_name' => 'Aegean', 'flight_number' => '608', 'departure_airport' => 'ATH', 'arrival_airport' => 'LHR', 'departure_time_local' => '2027-01-17T19:10:00', 'arrival_time_local' => '2027-01-17T21:15:00'];
$trip = fn (string $id, int $price, string $currency) => ['ignav_id' => $id, 'price' => ['amount' => $price, 'currency' => $currency], 'outbound' => ['duration_minutes' => 245, 'segments' => [$leg]], 'bags' => ['carry_on' => 1]];
$sold = fn (int $amount) => ['legs' => ['outbound'], 'links' => [['url' => 'aegeanair.com/x', 'price' => ['amount' => $amount, 'currency' => 'EUR']]]];
$day = ['from' => 'ATH', 'to' => 'LHR', 'date' => '2027-01-17', 'until' => '2027-01-17', 'cabin' => 'economy'];
$http = new FakeHttp([json_encode(['itineraries' => [$trip('dear', 120, 'EUR'), $trip('low', 84, 'EUR'), $trip('dollars', 50, 'USD')]]), json_encode(['booking_options' => [$sold(86)]]), json_encode(['itineraries' => [$trip('dollars', 50, 'USD')]]), json_encode(['itineraries' => [$trip('low', 84, 'EUR')]]), json_encode(['booking_options' => [$sold(0)]])]);
$ignav = new Ignav($http, 'key');
$got = $ignav->answer('route', $day);
same(['A3' => 'Aegean'], $got['airlines'], 'the airline has its name');
$got = $got['fares'][0];
same(['GR', 'low'], [json_decode($http->sent[0], true)['market'], json_decode($http->sent[1], true)['ignav_id']], 'Ignav is asked for euros, and for the link of the lowest fare');
same([86, 'https://aegeanair.com/x', 'A3608', 0, 1], [$got['price'], $got['url'], $got['segments'][0]['flight'], $got['stops'], $got['cabin_bags']], 'its fare');
same([[], 3], [$ignav->answer('route', $day)['fares'], count($http->sent)], 'dollars are no fare and cost no second call');
same(84, $ignav->answer('route', $day)['fares'][0]['price'], 'a link without a price has the price of the search');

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

/** The site: hands out questions once and keeps what is delivered. */
class FakeSite extends Webhook
{
    /** @var list<array<string, mixed>> */
    public array $got = [];

    public int $down = 0;

    public function __construct(private array $lookups, private int $perHour = 500) {}

    public function send(string $path, array $data): array
    {
        if ($this->down-- > 0) {
            throw new RuntimeException('asleep');
        }
        if ($path === 'hooks/lookups') {
            $give = $this->lookups;
            $this->lookups = [];

            return ['lookups' => $give, 'interval_ms' => 1000, 'per_hour' => $this->perHour];
        }
        $this->got[] = $data;

        return ['stored' => 1];
    }
}
foreach (['MANY' => 1500, 'MINUTES' => 50, 'SPARE' => 60, 'TOGETHER' => 60, 'IDLE' => 75, 'LONGEST' => 600] as $name => $value) {
    define($name, $value);
}
$ask = fn (int $n) => array_map(fn ($i) => ['id' => $i, 'source' => 'kiwi', 'kind' => 'explore', 'params' => []], range(1, $n));
$source = fn (Http $http, int $refuseAt = 0) => new class($http, $refuseAt)
{
    public function __construct(private Http $http, private int $refuseAt) {}

    public function answer(): array
    {
        if (++$this->http->asked === $this->refuseAt) {
            throw new SlowDown(600, 'kiwi answered 429');
        }

        return ['fares' => [], 'places' => ['ATH' => 'Athens']];
    }
};
$http = new Http;
$full = new FakeSite($ask(5));
ob_start();
(new Courier($http, $full, ['kiwi' => new class { public function answer(): array { return ['fares' => array_fill(0, 800, [])]; } }]))->batch(time() + 60);
ob_end_clean();
same([2, 2, 1], array_map(fn ($d) => count($d['answers']), $full->got), 'a delivery holds no more than the site can store in time');
$slept = [];
$run = function (FakeSite $site, int $refuseAt = 0, int $seconds = 60) use ($source, &$slept): array {
    $http = new Http;
    $courier = new Courier($http, $site, ['kiwi' => $source($http, $refuseAt)], function (int $s) use (&$slept) {
        $slept[] = $s;
    });
    $courier->wait = 0;
    ob_start();
    $code = $courier->batch(time() + $seconds);
    ob_end_clean();

    return [$code, array_map(fn ($d) => [count($d['answers']), $d['questions'], count($d['release'] ?? []), $d['refused'] ?? 0, $d['last'] ?? false], $site->got)];
};
same([0, [[60, 60, 0, 0, false], [60, 60, 0, 0, false], [10, 10, 0, 0, true]]], $run(new FakeSite($ask(130))), 'a batch comes in parts, the last one marked');
same([0, [[40, 40, 90, 0, true]]], $run(new FakeSite($ask(130), 100)), 'the hourly limit holds, the rest is given back');
same([0, [[60, 60, 0, 0, false], [4, 5, 66, 600, true]]], $run(new FakeSite($ask(130)), 65), 'a refusal too long for this hour is reported');
same([0, [[60, 60, 0, 0, false], [4, 5, 0, 0, false], [60, 60, 0, 0, false], [6, 6, 0, 0, true]]], $run(new FakeSite($ask(130)), 65, 3000), 'after a short rest it goes on');
same([600], $slept, 'as long as the source asked for');
same([0, [[0, 0, 3, 0, true]]], $run(new FakeSite($ask(3)), 0, -1), 'out of time');
$site = new FakeSite($ask(2));
$site->down = 3;
same([0, [[2, 2, 0, 0, true]]], $run($site), 'a site that wakes up slowly');
$site->down = 9;
same(1, $run($site)[0], 'a site that is down fails the run');
