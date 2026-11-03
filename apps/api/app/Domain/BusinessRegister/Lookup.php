<?php

namespace App\Domain\BusinessRegister;

/**
 * Výsledek hledání v registru. `total` je počet všech shod v registru (u `too_many` a
 * `unavailable` neznámý, tedy null); `matches` je nejvýš tolik shod, kolik si volající řekl.
 */
final readonly class Lookup
{
    /**
     * @param  list<RegisteredBusiness>  $matches
     */
    private function __construct(
        public LookupStatus $status,
        public array $matches,
        public ?int $total,
    ) {}

    /**
     * @param  list<RegisteredBusiness>  $matches
     */
    public static function of(array $matches, int $total): self
    {
        return $matches === [] ? self::notFound() : new self(LookupStatus::Found, $matches, max($total, count($matches)));
    }

    public static function notFound(): self
    {
        return new self(LookupStatus::NotFound, [], 0);
    }

    public static function tooMany(): self
    {
        return new self(LookupStatus::TooMany, [], null);
    }

    public static function unavailable(): self
    {
        return new self(LookupStatus::Unavailable, [], null);
    }

    /**
     * Jediný subjekt z hledání podle IČO.
     *
     * @throws RegisterRejected subjekt v registru není, nebo registr neodpovídá
     */
    public function single(): RegisteredBusiness
    {
        if ($this->status === LookupStatus::Unavailable) {
            throw RegisterRejected::unavailable();
        }

        return $this->matches[0] ?? throw RegisterRejected::notFound();
    }
}
