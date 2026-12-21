<?php

namespace App\Domain\Rules\Book;

use App\Domain\Rules\RuleInEffect;
use App\Support\Time\IsoTimeRange;
use App\Support\Time\Timezone;

/**
 * Jedna platná dohoda firmy, jak ji ukáže oddíl Dohody v Šuplíku ({@see RuleBook}, #262): dohoda s větou, původem,
 * rozsahem a začátkem platnosti, k tomu popisek rozsahu pro člověka a jestli ji vynucuje kód, nebo je to věta, kterou
 * se Bára řídí. Vypínač ukončí verzi `$rule->versionId`.
 *
 * Bára dostane dohodu v téže podobě ({@see self::described()}) ve výpisu nástroje `end_rule` i při čtení druhu záznamu `agreements`.
 */
final readonly class RuleBookEntry
{
    public function __construct(
        public RuleInEffect $rule,
        public bool $enforced,
        public string $scopeLabel,
    ) {}

    /**
     * Dohoda pro model: ID verze (to, co bere `end_rule`), věta, pro koho platí (popisek z databáze), původ (výchozí je
     * `default`), jestli ji vynucuje kód, a od kdy platí v pásmu firmy.
     *
     * @return array{id: string|null, sentence: string, applies_to: string, origin: string|null, enforced: bool, valid_from: string|null}
     */
    public function described(Timezone $timezone): array
    {
        return [
            'id' => $this->rule->versionId,
            'sentence' => $this->rule->sentence,
            'applies_to' => $this->scopeLabel,
            'origin' => $this->rule->origin?->value,
            'enforced' => $this->enforced,
            'valid_from' => $this->rule->validFrom === null ? null : IsoTimeRange::instantIn($this->rule->validFrom, $timezone),
        ];
    }
}
