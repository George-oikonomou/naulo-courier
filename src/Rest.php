<?php

/** Leaves a source alone after it refused us, twice as long each time in a row. */
class Rest
{
    private const LONGEST = 21600;

    /** @var array<string, int> */
    private array $until = [];

    /** @var array<string, int> */
    private array $refusals = [];

    public function over(string $source): bool
    {
        return ($this->until[$source] ?? 0) < time();
    }

    /** @return int seconds of rest; never less than the source asked for */
    public function refused(string $source, int $seconds): int
    {
        $seconds = max(300, $seconds);
        $times = $this->refusals[$source] = min(10, ($this->refusals[$source] ?? 0) + 1);
        $rest = max($seconds, min(self::LONGEST, $seconds * 2 ** ($times - 1)));
        $this->until[$source] = time() + $rest;

        return $rest;
    }

    public function answered(string $source): void
    {
        unset($this->refusals[$source]);
    }
}
