<?php

namespace App\Domain\Rules\Book;

use App\Domain\Actions\Rejection;
use App\Domain\Company\Persona\AssistantPersonas;
use App\Domain\Rules\Kinds\EndsInOwnWords;
use App\Domain\Rules\Kinds\RuleKinds;
use App\Support\Tenancy\CompanyContext;

/**
 * Otázka, jestli se Bára dohodou už řídit nemá (#1616): stejná na kartě z rozhovoru i u vypínače v Šuplíku (#2538). Říká větu
 * dohody a pro koho platí, takže nemůže mluvit o jiné dohodě, než jaká skončí, a co bude platit potom: dohoda, která ji
 * převezme, výchozí stav druhu, nebo že se Bára zeptá ({@see RuleBook::after()}). Ve firmě z kontextu.
 */
final readonly class EndQuestion
{
    /** Kód odmítnutí, když taková platná dohoda ve firmě není (skončila, je nahrazená, nebo je to cizí ID). */
    public const string NOT_IN_FORCE = 'rule_not_in_force';

    /** Věta dohody, kterou Bára přestane dodržovat, a pro koho platila; za ní, co bude platit potom. */
    private const string CARD = 'Přestanu se řídit: „%s“ Platí pro: %s.%s';

    /** Potom platí dohody nebo výchozí stav druhu (věty v uvozovkách za sebou). */
    private const string THEN = ' Pak platí: %s';

    /** Potom se Bára zeptá. */
    private const string ASKS = ' Pak se zeptám.';

    /** Potom platí dohody a ve zbytku se Bára zeptá. */
    private const string OTHERWISE_ASKS = ' Jinak se zeptám.';

    /** Dohoda pro roli nebo skupinu, když člen může mít jinou téhož druhu pro svou roli nebo skupinu (rozhodl orchestrátor). */
    private const string MEMBERS = ' Kdo má jinou dohodu pro svou roli nebo skupinu, u toho platí ta.';

    public function __construct(private RuleBook $rules, private RuleKinds $kinds, private AssistantPersonas $personas) {}

    /**
     * Platná dohoda firmy s verzí `$versionId`.
     *
     * @throws Rejection {@see self::NOT_IN_FORCE}
     */
    public function entry(string $versionId): RuleBookEntry
    {
        return array_find($this->rules->entries(), fn (RuleBookEntry $entry): bool => $entry->rule->versionId === strtolower($versionId))
            ?? throw new Rejection(self::NOT_IN_FORCE, 'Taková platná dohoda ve firmě není: mezitím skončila, nebo ji nahradila jiná.');
    }

    public function text(RuleBookEntry $entry): string
    {
        $kind = $this->kinds->get($entry->rule->kind);
        $own = $kind instanceof EndsInOwnWords ? $kind->endText($entry->rule->params, $this->personas->of(CompanyContext::active())->tradesmanAddress) : null;

        return $own ?? sprintf(self::CARD, $entry->rule->sentence, $entry->scopeLabel, $this->after($entry));
    }

    /** Co bude platit potom ({@see RuleBook::after()}), za větu o dohodě. */
    private function after(RuleBookEntry $entry): string
    {
        $after = $this->rules->after($entry->rule);
        $then = $after['sentences'] === [] ? '' : sprintf(self::THEN, implode(' ', array_map(fn (string $sentence) => "„{$sentence}“", $after['sentences'])));
        $asks = $then === '' ? self::ASKS : self::OTHERWISE_ASKS;

        return $then.($after['asks'] ? $asks : '').($after['members'] ? self::MEMBERS : '');
    }
}
