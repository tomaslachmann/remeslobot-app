<?php

namespace App\Domain\BusinessRegister\Drivers\Fake;

use App\Domain\BusinessRegister\Drivers\BusinessRegisterDriver;
use App\Domain\BusinessRegister\Ico;
use App\Domain\BusinessRegister\Lookup;
use App\Domain\BusinessRegister\RegisteredBusiness;
use Closure;

/**
 * Registr bez sítě pro testy. Odpovědi se mu nastaví předem: subjekty podle IČO a na přesný
 * dotaz jménem seznam shod. Dotaz nijak neporovnává ani neupravuje, jen si ho zapamatuje,
 * aby test ověřil, že došel beze změny. Výpadek nastaví {@see unavailable()}.
 */
final class FakeBusinessRegister implements BusinessRegisterDriver
{
    /** @var array<string, RegisteredBusiness> */
    private array $byIco = [];

    /** @var array<string, Lookup|list<RegisteredBusiness>> */
    private array $answers = [];

    private bool $down = false;

    /** @var list<string> */
    private array $broken = [];

    /** @var list<string> */
    private array $queries = [];

    /** @var (Closure(): void)|null */
    private ?Closure $onLookup = null;

    public function name(): string
    {
        return 'fake';
    }

    public function findByIco(Ico $ico): Lookup
    {
        $this->onLookup?->__invoke();
        $business = $this->byIco[$ico->value] ?? null;

        return match (true) {
            $this->down || in_array($ico->value, $this->broken, true) => Lookup::unavailable(),
            $business === null => Lookup::notFound(),
            default => Lookup::of([$business], 1),
        };
    }

    public function searchByName(string $query, int $limit): Lookup
    {
        $this->onLookup?->__invoke();
        $this->queries[] = $query;
        $answer = $this->answers[$query] ?? [];

        return match (true) {
            $this->down => Lookup::unavailable(),
            $answer instanceof Lookup => $answer,
            default => Lookup::of(array_slice($answer, 0, $limit), count($answer)),
        };
    }

    /** Subjekty, které registr najde podle IČO. */
    public function add(RegisteredBusiness ...$businesses): void
    {
        foreach ($businesses as $business) {
            $this->byIco[$business->ico->value] = $business;
        }
    }

    /** Na přesně tento dotaz jménem registr vrátí tyto shody (a najde je i podle IČO). */
    public function answer(string $query, RegisteredBusiness ...$businesses): void
    {
        $this->answers[$query] = array_values($businesses);
        $this->add(...$businesses);
    }

    /** Na přesně tento dotaz jménem registr odpoví, že shod je příliš mnoho. */
    public function tooMany(string $query): void
    {
        $this->answers[$query] = Lookup::tooMany();
    }

    /** Registr neodpovídá (výpadek, timeout). */
    public function unavailable(bool $down = true): void
    {
        $this->down = $down;
    }

    /** Jen na tohle IČO registr odpoví nečekaně, což je pro volajícího totéž co výpadek; ostatní vede dál. */
    public function brokenFor(string $ico): void
    {
        $this->broken[] = $ico;
    }

    /** Zavolá se při každém dotazu do registru (test tak ověří, v jakém stavu volající čeká na síť). */
    public function onLookup(Closure $probe): void
    {
        $this->onLookup = $probe;
    }

    /** @return list<string> dotazy jménem v pořadí, jak přišly */
    public function queries(): array
    {
        return $this->queries;
    }
}
