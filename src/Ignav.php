<?php

/** Ignav fares API. Its free calls are few, so the main site only asks it about watched flights. */
class Ignav
{
    public function __construct(private Http $http, #[SensitiveParameter] private string $key) {}

    /** @param array<string, mixed> $p @return array<string, mixed> */
    public function answer(string $kind, array $p): array
    {
        $post = fn (string $path, array $body) => json_decode($this->http->post("https://ignav.com/api/$path", json_encode($body), ['Content-Type: application/json', "X-Api-Key: $this->key"]), true);
        $data = $post('fares/one-way', ['origin' => $p['from'], 'destination' => $p['to'], 'departure_date' => $p['date'], 'cabin_class' => $p['cabin'] === 'premium' ? 'premium_economy' : $p['cabin']]);
        $rows = [];
        foreach (array_slice($data['itineraries'] ?? [], 0, 1) as $i) { // each booking link costs a call
            $links = $post('fares/booking-links', ['ignav_id' => $i['ignav_id']]);
            $link = $links['booking_options'][0]['links'][0] ?? null;
            $legs = $i['outbound']['segments'] ?? [];
            if (! $link || ! $legs || ($i['price']['currency'] ?? '') !== 'EUR') {
                continue;
            }
            $end = end($legs);
            $rows[] = ['from' => $p['from'], 'to' => $p['to'], 'date' => $p['date'], 'cabin' => $p['cabin'], 'price' => $link['price']['amount'] ?? $i['price']['amount'], 'url' => $link['url'],
                'stops' => count($legs) - 1, 'minutes' => $i['outbound']['duration_minutes'] ?? null, 'airline' => $legs[0]['marketing_carrier_code'] ?? null,
                'departs' => $legs[0]['departure_time_local'] ?? null, 'arrives' => $end['arrival_time_local'] ?? null];
        }

        return ['fares' => $rows];
    }
}
