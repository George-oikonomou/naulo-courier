<?php

/** Kiwi.com's public search server for assistants. */
class Kiwi
{
    private const CABINS = ['economy' => 'M', 'premium' => 'W', 'business' => 'C', 'first' => 'F'];

    private const PER_PAGE = 15;

    /** @var array<string, string> */
    private array $places = [];

    /** @var array<string, string> */
    private array $airlines = [];

    /** "cabin" or "checked" when prices should have that bag in them. */
    private string $bag = '';

    public function __construct(private Http $http) {}

    /** @param array<string, mixed> $p @return array<string, mixed> */
    public function answer(string $kind, array $p): array
    {
        $this->places = $this->airlines = [];
        // With a bag, the price without one is asked too: only the two together tell what the bag costs.
        $out = [];
        foreach (array_unique(['', $p['bag'] ?? '']) as $this->bag) {
            $out = array_merge_recursive($out, $this->ask($kind, $p));
        }
        $this->bag = '';

        return $out + ['places' => $this->places, 'airlines' => $this->airlines];
    }

    /** @param array<string, mixed> $p @return array<string, list<array<string, mixed>>> */
    private function ask(string $kind, array $p): array
    {
        return match ($kind) {
            'explore' => ['fares' => $this->explore($p)],
            'route' => ['fares' => $this->fares($this->search([
                'flyFrom' => $p['from'], 'flyTo' => $p['to'], 'departureDate' => $this->date(max($p['date'], gmdate('Y-m-d', time() + 86400))),
                'departureDateTo' => $this->date($p['until']), 'cabinClass' => self::CABINS[$p['cabin']], 'sort' => 'price',
            ]), $p['cabin'])],
            'everywhere' => ['fares' => $this->everywhere($p)],
            'steal' => ['fares' => $this->fares($this->search([
                'flyFrom' => $p['from'], 'flyTo' => $p['to'], 'departureDate' => $this->date(max($p['date'], gmdate('Y-m-d', time() + 86400))),
                'departureDateTo' => $this->date($p['until']), 'price_to' => $p['max'], 'sort' => 'price',
            ] + ($p['to'] === 'anywhere' ? ['one_for_city' => true] : [])), 'economy')],
            'getaway' => ['getaways' => $this->getaways($p)],
        };
    }

    /**
     * Fifteen results come at a time, so the next page asks for prices from the last one up.
     *
     * @return list<array<string, mixed>>
     */
    private function explore(array $p): array
    {
        $all = [];
        $from = 0;
        for ($page = 0; $page < ($p['pages'] ?? 1); $page++) {
            $list = $this->search(['flyFrom' => $p['from'], 'flyTo' => 'anywhere', 'departureDate' => $this->date($p['date']), 'one_for_city' => true, 'sort' => 'price']
                + ($page ? ['price_from' => $from, 'max_sector_stopovers' => 0] : []));
            $all = [...$all, ...$this->fares($list, 'economy')];
            $last = $list ? (int) floor(max(array_column($list, 'price'))) : 0;
            if (count($list) < self::PER_PAGE || $last <= $from) {
                break;
            }
            $from = $last;
        }

        return $all;
    }

    /**
     * The lowest fare to each city in a month: of a list of airports, or anywhere, some pages deep.
     *
     * @return list<array<string, mixed>>
     */
    private function everywhere(array $p): array
    {
        $all = [];
        $from = 0;
        for ($page = 0; $page < ($p['pages'] ?? 1); $page++) {
            $list = $this->search(['flyFrom' => $p['from'], 'flyTo' => $p['to'], 'departureDate' => $this->date(max($p['date'], gmdate('Y-m-d', time() + 86400))), 'departureDateTo' => $this->date($p['until']),
                'one_for_city' => true, 'sort' => 'price'] + ($page ? ['price_from' => $from] : []));
            $all = [...$all, ...$this->fares($list, 'economy')];
            $last = $list ? (int) floor(max(array_column($list, 'price'))) : 0;
            if (count($list) < self::PER_PAGE || $last <= $from) {
                break;
            }
            $from = $last;
        }

        return $all;
    }

    /** @return list<array<string, mixed>> */
    private function getaways(array $p): array
    {
        $rows = [];
        $from = 0;
        for ($page = 0; $page < ($p['pages'] ?? 1); $page++) {
            $list = $this->search(['flyFrom' => $p['from'], 'flyTo' => $p['to'] ?? 'anywhere', 'departureDate' => $this->date($p['date']), 'nights_in_dst_from' => $p['nights'][0], 'nights_in_dst_to' => $p['nights'][1], 'sort' => 'price']
                + (isset($p['to']) ? [] : ['one_for_city' => true]) + ($page ? ['price_from' => $from] : []));
            foreach ($list as $i) {
                $out = $this->leg($i['outbound'] ?? null);
                $back = $this->leg($i['inbound'] ?? null);
                if ($out && $back) {
                    $rows[] = ['from' => $out['from'], 'to' => $out['to'], 'date' => substr($out['departs'], 0, 10), 'back' => substr($back['departs'], 0, 10), 'price' => $i['price'],
                        'stops' => max($out['stops'], $back['stops']), 'airline' => $out['airline'], 'url' => $i['bookingUrl']] + $this->bags($i);
                }
            }
            $last = $list ? (int) floor(max(array_column($list, 'price'))) : 0;
            if (count($list) < self::PER_PAGE || $last <= $from) {
                break;
            }
            $from = $last;
        }

        return $rows;
    }

    /** @return list<array<string, mixed>> */
    private function fares(array $list, string $cabin): array
    {
        $rows = [];
        foreach ($list as $i) {
            // A business search may mix in economy flights. Only what is wholly that cabin counts.
            $cabins = array_unique(array_column($i['outbound']['segments'] ?? [], 'cabinClass'));
            if ($cabin !== 'economy' && (count($cabins) !== 1 || ! str_starts_with(strtolower($cabins[0]), substr($cabin, 0, 5)))) {
                continue;
            }
            if ($leg = $this->leg($i['outbound'] ?? null)) {
                $rows[] = $leg + ['date' => substr($leg['departs'], 0, 10), 'cabin' => $cabin, 'price' => $i['price'], 'url' => $i['bookingUrl']] + $this->bags($i);
            }
        }

        return $rows;
    }

    /** @return array<string, mixed> a price with a bag says so, or the site would take it for the plain one */
    private function bags(array $i): array
    {
        return $this->bag ? ['bag' => $this->bag] : ['cabin_bags' => $i['baggage']['cabinBag'] ?? null, 'checked_bags' => $i['baggage']['checkedBag'] ?? null];
    }

    /** @return array<string, mixed>|null */
    private function leg(?array $leg): ?array
    {
        $segments = $leg['segments'] ?? [];
        if (! $segments) {
            return null;
        }
        foreach ($segments as $s) {
            $this->places += [$s['from'] => $s['fromCity'] ?? '', $s['to'] => $s['toCity'] ?? ''];
            $this->airlines += [$s['carrier'] => $s['carrierName'] ?? ''];
        }

        return [
            'from' => $leg['from'], 'to' => $leg['to'], 'departs' => $leg['departureTime'], 'arrives' => $leg['arrivalTime'], 'stops' => $leg['stops'],
            'minutes' => intdiv($leg['durationSeconds'] ?? 0, 60), 'airline' => $segments[0]['carrier'],
            'segments' => array_map(fn ($s) => ['from' => $s['from'], 'to' => $s['to'], 'airline' => $s['carrier'], 'flight' => $s['flightNumber'], 'departs' => $s['departureTime'], 'arrives' => $s['arrivalTime']], $segments),
        ];
    }

    /** @return list<array<string, mixed>> */
    private function search(array $arguments): array
    {
        $arguments += $this->bag ? ['adults_hand_bags' => [(int) ($this->bag === 'cabin')], 'adults_hold_bags' => [(int) ($this->bag === 'checked')]] : [];
        $body = json_encode(['jsonrpc' => '2.0', 'id' => 1, 'method' => 'tools/call', 'params' => ['name' => 'search-flight', 'arguments' => $arguments + ['currency' => 'EUR']]]);
        $text = $this->http->post('https://mcp.kiwi.com', $body, ['Content-Type: application/json', 'Accept: application/json, text/event-stream']);
        $result = preg_match('/^data: (.+)$/m', $text, $m) ? json_decode($m[1], true)['result'] ?? null : null;
        $answer = $result['content'][0]['text'] ?? 'no result';
        $data = json_decode($answer, true);
        if (! isset($data['itineraries']) || ($result['isError'] ?? false)) {
            if (is_array($data) && ($data['resultsCount'] ?? null) === 0) {
                return [];
            }
            throw new RuntimeException('Kiwi.com: '.substr($answer, 0, 120));
        }

        return $data['itineraries'];
    }

    private function date(string $day): string
    {
        return implode('/', array_reverse(explode('-', $day)));
    }
}
