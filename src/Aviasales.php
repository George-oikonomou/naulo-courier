<?php

/** Aviasales Data API (Travelpayouts): fares its visitors found in the past days. */
class Aviasales
{
    public function __construct(private Http $http, #[SensitiveParameter] private string $token) {}

    /** @param array<string, mixed> $p @return array<string, mixed> */
    public function answer(string $kind, array $p): array
    {
        $rows = [];
        foreach (array_unique([substr($p['date'], 0, 7), substr($p['until'], 0, 7)]) as $month) {
            $data = json_decode($this->http->get('https://api.travelpayouts.com/aviasales/v3/prices_for_dates?'.http_build_query([
                'origin' => $p['from'], 'destination' => $p['to'], 'departure_at' => $month, 'one_way' => 'true', 'currency' => 'eur', 'sorting' => 'price', 'limit' => 300,
            ]), ["X-Access-Token: $this->token"]), true);
            foreach ($data['data'] ?? [] as $f) {
                $day = substr($f['departure_at'], 0, 10);
                if ($day >= $p['date'] && $day <= $p['until']) {
                    $rows[] = ['from' => $f['origin_airport'], 'to' => $f['destination_airport'], 'date' => $day, 'cabin' => 'economy', 'price' => $f['price'], 'url' => 'https://www.aviasales.com'.$f['link'],
                        'stops' => $f['transfers'], 'minutes' => $f['duration_to'] ?? null, 'airline' => $f['airline'], 'departs' => $f['departure_at']];
                }
            }
        }

        return ['fares' => $rows];
    }
}
