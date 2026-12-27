<?php

/** Ignav fares API: what airlines ask on their own sites. Its free calls are few, so the main site only asks it about watched flights. */
class Ignav
{
    public function __construct(private Http $http, #[SensitiveParameter] private string $key) {}

    /** @param array<string, mixed> $p @return array<string, mixed> */
    public function answer(string $kind, array $p): array
    {
        // Without a market the prices are American, in dollars.
        $data = $this->post('fares/one-way', ['origin' => $p['from'], 'destination' => $p['to'], 'departure_date' => $p['date'], 'market' => 'GR', 'cabin_class' => $p['cabin'] === 'premium' ? 'premium_economy' : $p['cabin']]);
        $euro = fn (array $x) => ($x['price']['currency'] ?? '') === 'EUR' && ($x['price']['amount'] ?? 0) > 0;
        $list = array_filter($data['itineraries'] ?? [], fn ($i) => $euro($i) && ($i['outbound']['segments'] ?? []));
        usort($list, fn ($a, $b) => $a['price']['amount'] <=> $b['price']['amount']);
        $rows = [];
        foreach (array_slice($list, 0, 1) as $i) { // each booking link costs a call
            try {
                $options = $this->post('fares/booking-links', ['ignav_id' => $i['ignav_id']])['booking_options'] ?? [];
            } catch (RuntimeException $e) {
                if ($e instanceof SlowDown || ! str_ends_with($e->getMessage(), ' 404')) {
                    throw $e;
                }
                $options = []; // nobody sells it, and asking again would only cost another search
            }
            $links = array_filter($options[0]['links'] ?? [], fn ($l) => ! empty($l['url']));
            usort($links, fn ($a, $b) => ($euro($a) ? $a['price']['amount'] : INF) <=> ($euro($b) ? $b['price']['amount'] : INF));
            fwrite(STDERR, 'ignav: '.json_encode(array_map(fn ($o) => [$o['legs'] ?? null, array_map(fn ($l) => [$l['provider_name'] ?? null, $l['fare_name'] ?? null, $l['price'] ?? null, parse_url($l['url'] ?? '', PHP_URL_SCHEME), parse_url($l['url'] ?? '', PHP_URL_HOST), strlen($l['url'] ?? '')], $o['links'] ?? [])], array_slice($options, 0, 4))).', '.count($options)." options\n");
            if (count($options) !== 1 || ! $links) { // more than one: several purchases, so not one price
                continue;
            }
            $legs = array_map(fn ($s) => ['from' => $s['departure_airport'], 'to' => $s['arrival_airport'], 'airline' => $s['marketing_carrier_code'], 'departs' => $s['departure_time_local'], 'arrives' => $s['arrival_time_local'],
                'flight' => $s['marketing_carrier_code'].preg_replace("/^{$s['marketing_carrier_code']}\\s*/", '', (string) $s['flight_number'])], $i['outbound']['segments']);
            $rows[] = ['from' => $legs[0]['from'], 'to' => $legs[count($legs) - 1]['to'], 'date' => $p['date'], 'cabin' => $p['cabin'], 'price' => $euro($links[0]) ? $links[0]['price']['amount'] : $i['price']['amount'],
                'url' => preg_replace('~^(?!https?://)~', 'https://', $links[0]['url']), 'stops' => count($legs) - 1, 'minutes' => $i['outbound']['duration_minutes'] ?? null, 'airline' => $legs[0]['airline'],
                'departs' => $legs[0]['departs'], 'arrives' => $legs[count($legs) - 1]['arrives'], 'segments' => $legs, 'cabin_bags' => $i['bags']['carry_on'] ?? null, 'checked_bags' => $i['bags']['checked'] ?? null];
        }

        return ['fares' => $rows];
    }

    /** @param array<string, mixed> $body @return array<string, mixed> */
    private function post(string $path, array $body): array
    {
        return json_decode($this->http->post("https://ignav.com/api/$path", json_encode($body), ['Content-Type: application/json', "X-Api-Key: $this->key"]), true) ?? [];
    }
}
