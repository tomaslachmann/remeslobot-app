<?php

namespace App\Domain\Rules\Book;

use App\Domain\People\Person;
use App\Domain\Rooms\RoomCustomer;
use App\Domain\Rules\Kinds\AreaAgreements;
use App\Domain\Rules\Kinds\DefaultsInCode;
use App\Domain\Rules\Kinds\HoldsBackAgreements;
use App\Domain\Rules\Kinds\MessageAreas;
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
    public function __construct(private RulesInEffect $rules, private RuleKinds $kinds, private ScopeTypes $scopes, private MessageAreas $areas) {}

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

    /**
     * Platné dohody, jejichž rozsah cíl `$target` pokrývá (firma, role a skupiny zákazníka, on sám, u zakázky i ona), od
     * nejnovější; s `$beyondCompany` jen ty, které neplatí pro celou firmu. Čte je druh záznamu `agreements` i čtení člověka a zakázky.
     *
     * @return list<RuleBookEntry>
     */
    public function covering(RuleTarget $target, bool $beyondCompany = false): array
    {
        return array_values(array_filter($this->entries(), function (RuleBookEntry $entry) use ($target, $beyondCompany): bool {
            return $this->scopes->get((string) $entry->rule->scopeType)->covers((string) $entry->rule->scopeId, $target)
                && ! ($beyondCompany && $entry->rule->coversEveryone($this->scopes));
        }));
    }

    /** Kolik dohod firmy teď platí (údaj na dlaždici přihrádky); popisky rozsahů kvůli počtu nečte. */
    public function count(): int
    {
        return count($this->rules->everything());
    }

    /**
     * Co bude platit pro tytéž lidi, až dohoda `$ending` skončí (#1616): věty dohod, které ji převezmou (vybrané stejně
     * jako při rozhodování, nejkonkrétnější vrstva, která o téže oblasti mluví, {@see AreaAgreements::onTopics()}),
     * a kde žádná není, výchozí stav druhu: věta (`fallback()` nebo {@see DefaultsInCode}), nebo že se Bára zeptá
     * (`asks`). Dohoda bez oblasti mluví o všech: převezmou ji dohody jednotlivých oblastí, ve zbytku výchozí stav.
     * Dohoda o širší oblasti pustí i užší, o které dosud rozhodovala („u peněz se ptej“ u člověka a firemní „nabídky připomínej sama“, #56).
     * Dohoda, která držela i dohodu jiné oblasti ({@see HoldsBackAgreements}), ji koncem pustí: patří mezi věty taky, ledaže ji
     * drží dál některá z těch, které převzaly, nebo sama nic nepouští (#1617).
     * Druh, jehož dohody platí najednou (volné věty), nic nepřevezme: každá další platí sama a dál. U zákazníka „mluvím
     * jen já“ ({@see RoomCustomer::silentPerson()}) brána nic nepovolí, takže nic nepřevezme ani tady. Dohoda pro
     * členy (role, skupina) má navíc `members`, když člen může mít jinou dohodu téhož druhu pro svou roli nebo skupinu
     * ({@see self::memberLayers()}). Ve firmě z kontextu.
     *
     * @return array{sentences: list<string>, asks: bool, members: bool}
     */
    public function after(RuleInEffect $ending): array
    {
        $kind = $this->kinds->get($ending->kind);
        $customer = $this->customerOf($ending);
        if ($kind->stacks() || ($customer !== null && RoomCustomer::silentPerson($customer))) {
            return ['sentences' => [], 'asks' => false, 'members' => false];
        }
        $current = $this->rules->layered($ending->kind, RuleTarget::forCustomer($customer));
        $layers = array_values(array_filter($current, fn (RuleInEffect $rule): bool => $rule->versionId !== $ending->versionId));
        $topic = AreaAgreements::topicOf($ending->params);
        // Užší oblasti, o kterých dohoda o širší dosud rozhodovala (#56).
        $narrower = array_filter($this->areas->names(), fn (string $area): bool => $area !== $topic && in_array($topic, $this->areas->covering($area), true)
            && AreaAgreements::onTopics($current, $this->areas->covering($area))?->versionId === $ending->versionId);
        // Bez oblasti mluví o všech: o zbytku (`null`) a o každé oblasti, o které mluví některá další vrstva.
        $topics = $topic !== null ? [$topic, ...$narrower] : array_unique([null, ...array_map(fn (RuleInEffect $rule) => AreaAgreements::topicOf($rule->params), $layers)]);
        $followers = [];
        $uncovered = false;
        foreach ($topics as $each) {
            $rule = $each === null
                ? array_find($layers, fn (RuleInEffect $rule): bool => AreaAgreements::topicOf($rule->params) === null)
                : AreaAgreements::onTopics($layers, $this->areas->covering($each));
            $uncovered = $uncovered || $rule === null;
            $followers = $rule === null ? $followers : [...$followers, $rule];
        }
        $held = $this->heldTopic($ending);
        $released = $held === null ? null : AreaAgreements::onTopic($layers, $held);
        if ($released !== null && ! array_any([...$followers, $released], fn (RuleInEffect $rule): bool => $this->heldTopic($rule) !== null)) {
            $followers[] = $released;
        }
        $sentences = array_map(fn (RuleInEffect $rule): string => $rule->sentence, $followers);
        $default = $uncovered ? $this->withoutAgreement($kind) : ['sentence' => null, 'asks' => false];

        return ['sentences' => array_values(array_unique([...$sentences, ...($default['sentence'] === null ? [] : [$default['sentence']])])), 'asks' => $default['asks'], 'members' => $this->memberLayers($ending)];
    }

    /**
     * Platí pro členy dohody `$ending` (rozsah bez jednoho zákazníka, který firmu celou nepokrývá: role, skupina) jiná
     * dohoda téhož druhu na takovém rozsahu, stejně nebo méně konkrétním, o téže oblasti ({@see AreaAgreements::overlap()}),
     * nebo na kterémkoli takovém rozsahu o oblasti, kterou `$ending` držela ({@see HoldsBackAgreements})?
     * Brána člena vrství podle všech jeho rolí a skupin, takže u něj může rozhodnout ta.
     */
    private function memberLayers(RuleInEffect $ending): bool
    {
        if (! $this->forMembers($ending)) {
            return false;
        }
        $specificity = $this->scopes->get((string) $ending->scopeType)->specificity();
        $held = $this->heldTopic($ending);
        $topic = AreaAgreements::topicOf($ending->params);
        $areas = $topic === null ? [null] : $this->areas->covering($topic);

        return array_find($this->rules->everything(), fn (RuleInEffect $rule): bool => $rule->kind === $ending->kind
            && $rule->versionId !== $ending->versionId
            && $this->forMembers($rule)
            && (($held !== null && AreaAgreements::overlap(AreaAgreements::topicOf($rule->params), $held))
                || ($this->scopes->get((string) $rule->scopeType)->specificity() <= $specificity
                    && array_any($areas, fn (?string $area): bool => AreaAgreements::overlap(AreaAgreements::topicOf($rule->params), $area))))) !== null;
    }

    /** Oblast, jejíž dohody dohoda `$rule` drží ({@see HoldsBackAgreements::heldTopic()}); `null`, když nic nebo to její druh neumí. */
    private function heldTopic(RuleInEffect $rule): ?string
    {
        $kind = $this->kinds->get($rule->kind);

        return $kind instanceof HoldsBackAgreements ? $kind->heldTopic($rule->params) : null;
    }

    /** Je dohoda pro členy: rozsah bez jednoho zákazníka, který prázdný cíl (celou firmu) nepokrývá? */
    private function forMembers(RuleInEffect $rule): bool
    {
        if ($rule->scopeType === null || $rule->scopeId === null) {
            return false;
        }
        $scope = $this->scopes->get($rule->scopeType);

        return $scope->customerId($rule->scopeId) === null && ! $scope->covers($rule->scopeId, new RuleTarget);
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
     * Zákazník rozsahu (člověk, zákazník zakázky) s rolemi, nebo `null`: pak je cílem jen firma. Co platí pro členy role
     * nebo skupiny podle jejich dalších rolí a skupin, řekne {@see self::memberLayers()}.
     */
    private function customerOf(RuleInEffect $rule): ?Person
    {
        $customer = $rule->scopeType === null ? null : $this->scopes->get($rule->scopeType)->customerId($rule->scopeId);

        return $customer === null ? null : Person::query()->with('roles')->find($customer);
    }
}
