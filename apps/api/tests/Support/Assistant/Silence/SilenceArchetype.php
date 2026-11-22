<?php

namespace Tests\Support\Assistant\Silence;

/**
 * Archetyp firmy pro test ticha (#248): kolik podnětů z událostí přijde za pracovní den a nad kolika subjekty
 * (místnostmi zákazníků). Čísla jsou předběžná konfigurace testu, schválená orchestrátorem 22. 11. 2026, ne
 * rozhodnutí zakladatele: ticket ani vize je neurčují. Události chodí jen v pracovní dny a o víkendu je klid.
 */
final readonly class SilenceArchetype
{
    public function __construct(
        public string $name,
        public int $eventsPerDay,
        public int $subjects,
    ) {}

    /**
     * OSVČ 3 události denně nad 2 subjekty, OSVČ s pomocníkem 6 nad 4, malá firma 15 nad 10 (předběžné, orchestrátor
     * 22. 11. 2026).
     *
     * @return array<string, array{self}>
     */
    public static function all(): array
    {
        return [
            'OSVČ' => [new self('OSVČ', 3, 2)],
            'OSVČ s pomocníkem' => [new self('OSVČ s pomocníkem', 6, 4)],
            'malá firma' => [new self('malá firma', 15, 10)],
        ];
    }
}
