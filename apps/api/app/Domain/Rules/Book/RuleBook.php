<?php

namespace App\Domain\Rules\Book;

use App\Domain\People\Person;
use App\Domain\Rules\Kinds\AreaAgreements;
use App\Domain\Rules\Kinds\DefaultsInCode;
use App\Domain\Rules\Kinds\RuleKind;
use App\Domain\Rules\Kinds\RuleKinds;
use App\Domain\Rules\RuleInEffect;
use App\Domain\Rules\RulesInEffect;
use App\Domain\Rules\RuleTarget;
use App\Domain\Rules\Scopes\ScopeTypes;

/**
 * Čtecí model oddílu Dohody v Šuplíku (#262): všechny dohody firmy, které teď platí ({@see RulesInEffect::everything()}),
 * od nejnovější. Vynucené (kód je drží) a volné (věty, kterými se Bára řídí) rozliší modul druhu, popisek rozsahu
 * modul rozsahu. Ukončené a nahrazené verze v něm nejsou. Čte ve firmě z kontextu (RLS).
 *
 * Aplikaci ho podává přihrádka Dohody (`Drawer\Sections\Agreements`, #295).
 * Stejné řádky s ID verze dostane Bára v nástroji `end_rule` (#1616): dohoda se ukončuje jen přes ni, vypínač v Šuplíku není.
 * Karta ukončení řekne i to, co bude platit potom ({@see self::after()}).
 */
final readonly class RuleBook
{
    public function __construct(private RulesInEffect $rules, private RuleKinds $kinds, private ScopeTypes $scopes) {}

    /** @return list<RuleBookEntry> */
    public function entries(): array
    {
        $entries = [];
        foreach ($this->rules->everything() as $rule) {
            // Kniha ukazuje jen dohody; výchozí věta bez dohody rozsah (a tedy popisek) nemá.
            $label = $rule->scopeLabel($this->scopes);
            if ($label !== null) {
                $entries[] = new RuleBookEntry($rule, $this->kinds->get($rule->kind)->enforced(), $label);
            }
        }

        return $entries;
    }

    /** Kolik dohod firmy teď platí (údaj na dlaždici přihrádky); popisky rozsahů kvůli počtu nečte. */
    public function count(): int
    {
        return count($this->rules->everything());
    }

    /**
     * Co bude platit pro tytéž lidi, až dohoda `$ending` skončí (#1616): věty dohod, které ji převezmou (vybrané stejně
     * jako při rozhodování, nejkonkrétnější vrstva, která o téže oblasti mluví, {@see AreaAgreements::onTopic()}),
     * a kde žádná není, výchozí stav druhu: věta (`fallback()` nebo {@see DefaultsInCode}), nebo že se Bára zeptá
     * (`asks`). Dohoda bez oblasti mluví o všech: převezmou ji dohody jednotlivých oblastí, ve zbytku výchozí stav.
     * Druh, jehož dohody platí najednou (volné věty), nic nepřevezme: každá další platí sama a dál. Ve firmě z kontextu.
     *
     * @return array{sentences: list<string>, asks: bool}
     */
    public function after(RuleInEffect $ending): array
    {
        $kind = $this->kinds->get($ending->kind);
        if ($kind->stacks()) {
            return ['sentences' => [], 'asks' => false];
        }
        $layers = array_values(array_filter(
            $this->rules->layered($ending->kind, $this->targetOf($ending)),
            fn (RuleInEffect $rule): bool => $rule->versionId !== $ending->versionId,
        ));
        $topic = AreaAgreements::topicOf($ending->params);
        // Bez oblasti mluví o všech: o zbytku (`null`) a o každé oblasti, o které mluví některá další vrstva.
        $topics = $topic !== null ? [$topic] : array_unique([null, ...array_map(fn (RuleInEffect $rule) => AreaAgreements::topicOf($rule->params), $layers)]);
        $followers = [];
        $uncovered = false;
        foreach ($topics as $each) {
            $rule = $each === null
                ? array_find($layers, fn (RuleInEffect $rule): bool => AreaAgreements::topicOf($rule->params) === null)
                : AreaAgreements::onTopic($layers, $each);
            $uncovered = $uncovered || $rule === null;
            $followers = $rule === null ? $followers : [...$followers, $rule->sentence];
        }
        $default = $uncovered ? $this->withoutAgreement($kind) : ['sentence' => null, 'asks' => false];

        return ['sentences' => array_values(array_unique([...$followers, ...($default['sentence'] === null ? [] : [$default['sentence']])])), 'asks' => $default['asks']];
    }

    /**
     * Výchozí stav druhu bez dohody: věta, nebo že se Bára zeptá.
     *
     * @return array{sentence: ?string, asks: bool}
     */
    private function withoutAgreement(RuleKind $kind): array
    {
        if ($kind instanceof DefaultsInCode) {
            $sentence = $kind->withoutAgreement();

            return ['sentence' => $sentence, 'asks' => $sentence === null];
        }

        return ['sentence' => $kind->fallback(), 'asks' => false];
    }

    /**
     * Pro koho dohoda platí jako cíl: zákazník rozsahu (člověk, zákazník zakázky) se svými rolemi a skupinami, jinak jen
     * firma. Vrstvy nad rolí a skupinou bez zákazníka kód nezná; nad nimi rozhoduje firemní dohoda.
     */
    private function targetOf(RuleInEffect $rule): RuleTarget
    {
        $customer = $rule->scopeType === null ? null : $this->scopes->get($rule->scopeType)->customerId($rule->scopeId);

        return RuleTarget::forCustomer($customer === null ? null : Person::query()->with('roles')->find($customer));
    }
}
