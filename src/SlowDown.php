<?php

/** A source said "too many requests" or "not you". */
class SlowDown extends RuntimeException
{
    public function __construct(public int $seconds, string $message = '')
    {
        parent::__construct($message);
    }
}
