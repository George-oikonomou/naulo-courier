<?php

/** Carries questions to the sources and answers to the site. */
class Courier
{
    public int $wait = 5; // seconds between two tries or two looks

    /** @param array<string, object> $sources */
    public function __construct(private Http $http, private Webhook $hook, private array $sources, private ?Closure $sleep = null)
    {
        $this->sleep ??= sleep(...);
    }

    /** @return int exit code */
    public function batch(int $end): int
    {
        $work = $this->send('hooks/lookups', ['sources' => array_keys($this->sources), 'limit' => 450, 'batch' => true]);
        if (! $work) {
            return 1;
        }
        $this->http->pause = max(1000, (int) $work['interval_ms']);
        $most = max(1, (int) $work['per_hour'] - SPARE);
        $ask = [];
        foreach ($work['lookups'] as $lookup) {
            $ask[$lookup['source']][] = $lookup;
        }
        $deliveries = [];
        foreach (array_intersect_key($this->sources, $ask) as $key => $source) {
            $start = $this->http->asked;
            $todo = $ask[$key];
            $over = fn () => time() >= $end || $this->http->asked - $start >= $most;
            $refusals = 0;
            do {
                $delivery = $this->ask($key, $todo, TOGETHER, $over);
                if (isset($delivery['refused'])) {
                    // Twice as long each time in a row. What does not fit in this hour, the site remembers.
                    $refusals = $delivery['answers'] ? 1 : $refusals + 1;
                    $rest = $delivery['refused'] * 2 ** ($refusals - 1);
                    if (time() + $rest < $end) {
                        ($this->sleep)($rest);
                        unset($delivery['refused']);
                    }
                }
                $deliveries[] = $delivery;
            } while ($todo && ! isset($delivery['refused']) && ! $over());
            $deliveries[array_key_last($deliveries)]['release'] = array_column($todo, 'id');
        }
        $failed = 0;
        foreach ($deliveries as $i => $delivery) {
            $failed += $this->deliver($delivery + ($i === array_key_last($deliveries) ? ['last' => true] : [])) ? 0 : 1;
        }

        return $failed ? 1 : 0;
    }

    public function now(): int
    {
        $end = time() + LONGEST;
        for ($last = time(); time() < min($end, $last + IDLE);) {
            $work = $this->send('hooks/lookups', ['sources' => array_keys($this->sources), 'limit' => 1, 'waiting' => true]);
            if (! $work) {
                return 1;
            }
            $this->http->pause = max(1000, (int) $work['interval_ms']);
            foreach ($work['lookups'] as $lookup) {
                $todo = [$lookup];
                $this->deliver($this->ask($lookup['source'], $todo, 1, fn () => false) + ['release' => array_column($todo, 'id')]);
                $last = time();
            }
            $work['lookups'] || sleep($this->wait);
        }

        return 0;
    }

    /** Downloads city pictures from Wikimedia Commons, slowly, and delivers them together so the site can sleep meanwhile. */
    public function photos(int $most): int
    {
        $work = $this->send('hooks/photos', ['want' => $most]);
        if (! $work) {
            return 1;
        }
        $this->http->pause = 1500;
        $got = [];
        foreach ($work['wanted'] as $photo) {
            try {
                $got[] = ['code' => $photo['code'], 'body' => base64_encode($this->http->get($photo['url']))];
            } catch (SlowDown $e) {
                self::say($e->getMessage()); // the rest is for another hour

                break;
            } catch (Throwable $e) {
                self::say("$photo[code]: ".$e->getMessage());
            }
        }
        $stored = $failed = 0;
        foreach (array_chunk($got, 5) as $some) {
            $done = $this->send('hooks/photos', ['photos' => $some]);
            $stored += $done['stored'] ?? 0;
            $failed += $done ? 0 : 1;
        }
        self::say(count($work['wanted']).' pictures wanted, '.count($got)." downloaded, $stored stored");

        return $failed ? 1 : 0;
    }

    /**
     * Asks one source until there is enough for one delivery. What was asked leaves $todo.
     *
     * @param  list<array<string, mixed>>  $todo
     * @return array<string, mixed>
     */
    private function ask(string $key, array &$todo, int $most, Closure $over): array
    {
        $delivery = ['id' => self::uuid(), 'source' => $key, 'questions' => 0, 'answers' => [], 'places' => [], 'airlines' => []];
        $before = $this->http->asked;
        $fares = 0;
        while ($todo && count($delivery['answers']) < $most && $fares < MANY && ! $over()) {
            try {
                $answer = $this->sources[$key]->answer($todo[0]['kind'], $todo[0]['params']);
                $delivery['places'] += $answer['places'] ?? [];
                $delivery['airlines'] += $answer['airlines'] ?? [];
                unset($answer['places'], $answer['airlines']);
                $delivery['answers'][] = ['id' => $todo[0]['id']] + $answer;
                $fares += count($answer['fares'] ?? []);
            } catch (SlowDown $e) {
                self::say($e->getMessage());
                $delivery['refused'] = $e->seconds; // the site decides how long it rests

                break;
            } catch (Throwable $e) {
                $delivery['answers'][] = ['id' => $todo[0]['id'], 'error' => substr($e->getMessage(), 0, 180)];
            }
            array_shift($todo);
        }

        return ['questions' => $this->http->asked - $before] + $delivery;
    }

    private function deliver(array $delivery): bool
    {
        $done = $this->send('hooks/fares', ['places' => (object) $delivery['places'], 'airlines' => (object) $delivery['airlines']] + $delivery);
        $errors = count(array_filter($delivery['answers'], fn ($a) => isset($a['error'])));
        self::say("$delivery[source]: $delivery[questions] questions, ".count($delivery['answers']).' answers, '.($done ? "$done[stored] stored" : 'NOT DELIVERED').($errors ? ", $errors failed" : ''));

        return $done !== null;
    }

    /** The site may just be waking up, so it gets a few chances. A delivery has a number, so twice does no harm. */
    private function send(string $path, array $data): ?array
    {
        for ($try = 1; ; $try++) {
            try {
                return $this->hook->send($path, $data);
            } catch (Throwable $e) {
                self::say("$path: ".$e->getMessage());
                if ($try >= 5) {
                    return null;
                }
                sleep($try * $this->wait);
            }
        }
    }

    private static function say(string $text): void
    {
        echo gmdate('H:i:s')." $text\n";
    }

    private static function uuid(): string
    {
        $b = random_bytes(16);
        $b[6] = chr(ord($b[6]) & 0x0F | 0x40);
        $b[8] = chr(ord($b[8]) & 0x3F | 0x80);

        return vsprintf('%s%s-%s-%s-%s-%s%s%s', str_split(bin2hex($b), 4));
    }
}
