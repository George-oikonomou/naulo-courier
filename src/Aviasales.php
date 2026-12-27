<?php

/** Aviasales Data API (Travelpayouts): fares its visitors found in the past days. */
class Aviasales
{
    public function __construct(private Http $http, #[SensitiveParameter] private string $token) {}

    /** @param array<string, mixed> $p @return array<string, mixed> */
    public function answer(string $kind, array $p): array
    {
        if ($kind === 'everywhere') {
            return ['fares' => $this->everywhere($p)];
        }
        $rows = [];
        foreach (array_unique([substr($p['date'], 0, 7), substr($p['until'], 0, 7)]) as $month) {
            array_push($rows, ...$this->ask(['origin' => $p['from'], 'destination' => $p['to'], 'departure_at' => $month, 'limit' => 300], $p));
        }

        return ['fares' => $rows];
    }

    /** The lowest fare from (or to) one airport and every place they know, on a day or in a month. Older ones than the site shows stay here. */
    private function everywhere(array $p): array
    {
        $side = isset($p['from']) ? ['origin' => $p['from']] : ['destination' => $p['to']];
        $rows = $this->ask($side + ['departure_at' => $p['date'] === $p['until'] ? $p['date'] : substr($p['date'], 0, 7), 'unique' => 'true', 'limit' => 1000], $p);

        return array_values(array_filter($rows, fn ($f) => ($f['seen'] ?? '9') >= gmdate('Y-m-d', time() - 3 * 86400)));
    }

    /** @param array<string, mixed> $query @param array<string, mixed> $p @return list<array<string, mixed>> */
    private function ask(array $query, array $p): array
    {
        $rows = [];
        $data = json_decode($this->http->get('https://api.travelpayouts.com/aviasales/v3/prices_for_dates?'.http_build_query($query + ['one_way' => 'true', 'currency' => 'eur', 'sorting' => 'price']), ["X-Access-Token: $this->token"]), true);
        foreach ($data['data'] ?? [] as $f) {
            $day = substr($f['departure_at'], 0, 10);
            if ($day >= $p['date'] && $day <= $p['until']) {
                $rows[] = $this->ticket($f) + ['from' => $f['origin_airport'], 'to' => $f['destination_airport'], 'date' => $day, 'cabin' => 'economy', 'price' => $f['price'], 'url' => 'https://www.aviasales.com'.$f['link'],
                    'stops' => $f['transfers'], 'minutes' => $f['duration_to'] ?? null, 'airline' => $f['airline'], 'departs' => $f['departure_at']];
            }
        }

        return $rows;
    }

    /**
     * What only the link tells: the day someone found this price, the arrival, and the whole time with the waits in it.
     * The answer itself counts the hours in the air, which for a flight with stops is not how long it takes.
     *
     * @return array<string, mixed>
     */
    private function ticket(array $f): array
    {
        parse_str((string) parse_url($f['link'], PHP_URL_QUERY), $q);
        $out = [];
        if (preg_match('/^(\d\d)(\d\d)(20\d\d)$/', (string) ($q['search_date'] ?? ''), $m)) {
            $out['seen'] = "$m[3]-$m[2]-$m[1]";
        }
        // Airline, departure and arrival in local time, minutes, airports.
        if (preg_match('/^[A-Z0-9]{2}(\d{10})(\d{10})(\d{6})[A-Z]{6,}/', (string) ($q['t'] ?? ''), $m) && gmdate('Y-m-d\TH:i', (int) $m[1]) === substr($f['departure_at'], 0, 16) && (int) $m[3] > 0) {
            return $out + ['arrives' => gmdate('Y-m-d\TH:i:s', (int) $m[2]), 'minutes' => (int) $m[3]];
        }

        return $out + ($f['transfers'] ? ['minutes' => null] : []);
    }
}
