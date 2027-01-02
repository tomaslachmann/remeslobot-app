<?php

namespace App\Domain\Rules\Preview;

use App\Domain\Actions\Rejection;
use App\Domain\Company\Persona\AssistantPersonas;
use App\Domain\Rules\Actions\AgreeRule;
use App\Domain\Rules\Authorization\Authorization;
use App\Domain\Rules\Authorization\Crossing;
use App\Domain\Rules\Authorization\Crossings;
use App\Domain\Rules\Kinds\NotesOnCard;
use App\Domain\Rules\Kinds\SpokenOnCard;
use App\Domain\Rules\RuleInEffect;
use App\Domain\Rules\RulesInEffect;
use App\Domain\Rules\RuleTargets;
use App\Domain\Rules\Scopes\ScopeTypes;
use App\Support\Tenancy\CompanyContext;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Support\Str;

/**
 * Co by platilo, kdyby řemeslník potvrdil dohody jedné karty (ADR 0051, #2538), ať je na ní jedna, nebo víc: výsledný stav
 * dohod, co karta ke každé řekne a o kterých střetech má rozhodnout. Vlastní pravidla nemá: stav skládá
 * {@see RulesInEffect::assuming()} a ptá se nad ním ten, kdo rozhoduje i jinak ({@see Authorization}, {@see Crossings}).
 * Stejně ho pod zámkem spočítá i zápis ({@see AgreeRules}), takže karta neslíbí nic, co by neplatilo. Karty, které teprve
 * čekají, do stavu nepatří: řemeslník je může zamítnout.
 */
final readonly class AgreementPreview
{
    /** Kolik dohod nese karta nejvýš. */
    public const int MAX_PARTS = 5;

    /**
     * @param  RulesInEffect  $then  dohody, jak by platily po zápisu
     * @param  non-empty-list<PreviewedAgreement>  $agreements  v pořadí vstupu
     * @param  list<string>  $notes  na co karta upozorní
     * @param  list<PreviewedCrossing>  $crossings  střety, zodpovězené i ty, které na odpověď čekají
     */
    private function __construct(public RulesInEffect $then, public array $agreements, public array $notes, public array $crossings) {}

    /**
     * Ve firmě z kontextu; nic se nezapíše. Odpovědi na střety, které ve výsledném stavu nejsou, se zahodí.
     *
     * @param  non-empty-list<AgreeRule>  $agreements
     * @param  list<int>|null  $chosen  pořadí dohod, které řemeslník nechal vybrané; `null` = všechny
     * @param  list<CrossingDecision>  $decisions
     *
     * @throws Rejection dohodu by nešlo zapsat, nebo dvě spolu platit nemůžou
     * @throws ModelNotFoundException člověk nebo zakázka rozsahu z jiné firmy
     */
    public static function of(array $agreements, ?array $chosen = null, array $decisions = []): self
    {
        $rules = app(RulesInEffect::class);
        $card = (string) Str::uuid7();
        $parts = array_map(fn (AgreeRule $rule): CardPart => CardPart::of($rule->originRef === null ? $rule->saidOn($card) : $rule, $rules, CompanyContext::active(), (string) Str::uuid7()), $agreements);
        foreach ($parts as $i => $part) {
            array_walk($parts, fn (CardPart $other, int $j) => $j < $i ? $part->requireBeside($other) : null);
        }
        $picked = array_filter($parts, fn (int $i): bool => $chosen === null || in_array($i, $chosen, true), ARRAY_FILTER_USE_KEY);
        $holds = array_map(fn (CardPart $part): bool => self::holds($part, array_values($picked), $rules), $picked);
        $written = array_filter($picked, fn (int $i): bool => ! $holds[$i], ARRAY_FILTER_USE_KEY);
        [$then, $crossings, $completed] = self::settled($written, array_values($picked), $rules, $decisions);

        return new self(
            $then,
            array_map(fn (CardPart $part, int $i): PreviewedAgreement => self::previewed($part, $completed[$i] ?? $part->rule, $picked, isset($picked[$i]), $holds[$i] ?? false, $then), $parts, array_keys($parts)),
            array_values(array_unique(array_filter(array_map(fn (CardPart $part): ?string => $part->draft->kind instanceof NotesOnCard ? $part->draft->kind->cardNote($part->draft->params, app(ScopeTypes::class)->get($part->draft->scopeType), $then) : null, $picked)))),
            $crossings,
        );
    }

    /**
     * Platí vybraná část `$part` už teď a vedle ostatních vybraných by nic nezměnila ({@see Crossings::changesNothing()})?
     * Kdo něco nahrazuje jinou hodnotou nebo ukončí, mění vždy; stejná dohoda, kterou by jiná část ukončila, se zapíše znovu.
     *
     * @param  list<CardPart>  $picked
     *
     * @throws Rejection
     */
    private static function holds(CardPart $part, array $picked, RulesInEffect $rules): bool
    {
        if ($part->same === null || $part->rule->supersedes !== null || $part->ended($picked) !== []) {
            return false;
        }
        $beside = $rules->assuming(...array_values(array_map(fn (CardPart $other): AgreeRule => $other->rule, array_filter($picked, fn (CardPart $other): bool => $other !== $part))));

        return ! array_any($beside->displaced(), fn (RuleInEffect $other): bool => $other->versionId === $part->same->versionId)
            && app(Crossings::class)->changesNothing($part->rule, $beside, $part->same);
    }

    /**
     * Výsledný stav po odpovědích na střety. Odpověď může jiný střet zrušit i přivést, proto se střety po každé počítají
     * znovu; dvojic je konečně mnoho a na zodpovězenou se znovu neptá.
     *
     * @param  array<int, CardPart>  $written
     * @param  list<CardPart>  $picked
     * @param  list<CrossingDecision>  $decisions
     * @return array{RulesInEffect, list<PreviewedCrossing>, array<int, AgreeRule>}
     *
     * @throws Rejection
     */
    private static function settled(array $written, array $picked, RulesInEffect $rules, array $decisions): array
    {
        $crossings = app(Crossings::class);
        $kept = [];
        do {
            $completed = array_map(fn (CardPart $part): AgreeRule => self::completed($part, $written, $picked, $rules, $kept), $written);
            $then = $rules->assuming(...array_values($completed));
            $open = array_map(fn (Crossing $crossing): PreviewedCrossing => self::crossing($crossing, $written, $decisions),
                $crossings->of($then, array_values(array_map(fn (PreviewedCrossing $each): Crossing => $each->crossing, array_filter($kept, fn (PreviewedCrossing $each): bool => $each->acts === false)))));
            $answered = array_values(array_filter($open, fn (PreviewedCrossing $crossing): bool => $crossing->acts !== null));
            $kept = [...$kept, ...$answered];
        } while ($answered !== []);
        $all = [...$kept, ...$open];
        usort($all, fn (PreviewedCrossing $a, PreviewedCrossing $b): int => $a->between <=> $b->between);

        return [$then, $all, $completed];
    }

    /**
     * Dohoda části, jak se zapíše. O čem řemeslník ve střetu rozhodl u stejné dohody, platí i pro zopakovanou; ne pro tu, kterou
     * výslovně nahrazuje novými slovy.
     *
     * @param  array<int, CardPart>  $written
     * @param  list<CardPart>  $picked
     * @param  list<PreviewedCrossing>  $kept
     */
    private static function completed(CardPart $part, array $written, array $picked, RulesInEffect $rules, array $kept): AgreeRule
    {
        $repeated = $part->same === null || $part->rule->supersedes !== null ? [] : $rules->settledWith($part->same);
        $settled = array_filter($kept, fn (PreviewedCrossing $crossing): bool => $crossing->acts === true && $crossing->agreements[0]->versionId === $part->versionId);
        $settles = [...$part->rule->settles, ...$repeated, ...array_map(fn (PreviewedCrossing $crossing): string => (string) $crossing->agreements[1]->versionId, $settled)];
        // Dohoda, o které rozhodl, může být na téže kartě zopakovaná taky a dostat nové ID.
        $current = fn (string $id): string => array_find($written, fn (CardPart $other): bool => $other->same?->versionId === $id)->versionId ?? $id;

        return $part->rule->completed(
            $part->replaced?->versionId,
            array_map(fn (RuleInEffect $rule): string => (string) $rule->versionId, $part->ended($picked)),
            array_values(array_unique(array_map($current, $settles))),
            $part->versionId,
        );
    }

    /**
     * Střet slovy karty: dohoda z karty první, ze dvou z karty ta, která úkon pouští. Na pořadí dohod na kartě tak nezáleží.
     *
     * @param  array<int, CardPart>  $written
     * @param  list<CrossingDecision>  $decisions
     */
    private static function crossing(Crossing $crossing, array $written, array $decisions): PreviewedCrossing
    {
        $ends = array_map(fn (RuleInEffect $rule): array => [array_find_key($written, fn (CardPart $part): bool => $part->versionId === $rule->versionId), $rule], [$crossing->allows, $crossing->holds]);
        usort($ends, fn (array $a, array $b): int => ($a[0] === null) <=> ($b[0] === null));
        [$one, $other] = $ends;
        $between = [(string) ($one[0] ?? $one[1]->versionId), (string) ($other[0] ?? $other[1]->versionId)];

        return new PreviewedCrossing($between, [$one[1], $other[1]], $crossing, array_find($decisions, fn (CrossingDecision $decision): bool => $decision->isAbout($between))?->acts);
    }

    /** @param  array<int, CardPart>  $picked */
    private static function previewed(CardPart $part, AgreeRule $rule, array $picked, bool $chosen, bool $holds, RulesInEffect $then): PreviewedAgreement
    {
        $draft = $part->draft;
        $card = array_values(array_map(fn (CardPart $other): array => ['kind' => $other->draft->kind->name(), 'params' => $other->draft->params], $picked));
        $says = $chosen && $draft->kind instanceof SpokenOnCard ? $draft->kind->spoken($draft->params, $card, $then, app(AssistantPersonas::class)->of(CompanyContext::active())->tradesmanAddress) : null;

        return new PreviewedAgreement(
            $rule,
            $draft->kind,
            $draft->sentence,
            $says ?? $draft->sentence,
            app(ScopeTypes::class)->get($draft->scopeType)->label($draft->scopeId),
            app(RuleTargets::class)->company()->covers($draft->scopeType, $draft->scopeId),
            // Stejnou dohodu zápis jen zopakuje, o nahrazení karta mluví, jen když o něm mluvil návrh.
            $chosen && ($part->same === null || $part->rule->supersedes !== null) ? $part->replaced : null,
            $part->replaceable,
            $chosen ? $part->ended(array_values($picked)) : [],
            $part->same,
            $chosen,
            $holds,
            $draft->caveat(),
        );
    }

    /**
     * Dohody, které se zapíšou, podle pořadí na kartě.
     *
     * @return array<int, PreviewedAgreement>
     */
    public function written(): array
    {
        return array_filter($this->agreements, fn (PreviewedAgreement $agreement): bool => $agreement->isWritten());
    }

    /** @return list<PreviewedCrossing> střety, na které řemeslník ještě neodpověděl */
    public function open(): array
    {
        return array_values(array_filter($this->crossings, fn (PreviewedCrossing $crossing): bool => $crossing->acts === null));
    }

    /** Jde kartu takhle potvrdit: je něco vybrané a o každém střetu řemeslník rozhodl? */
    public function isDecided(): bool
    {
        return array_any($this->agreements, fn (PreviewedAgreement $agreement): bool => $agreement->chosen) && $this->open() === [];
    }

    /**
     * Otisk toho, co karta ukazuje: vybrané dohody a jejich věty, co nahradí a ukončí, co už platí, upozornění a střety.
     * Jméno rozsahu v něm není, na zápisu nic nemění.
     */
    public function basis(): string
    {
        return hash('xxh128', json_encode([
            array_map(fn (PreviewedAgreement $agreement): array => $agreement->chosen ? [
                $agreement->rule->kind, $agreement->rule->scopeType, $agreement->rule->scopeId, $agreement->sentence, $agreement->says, $agreement->holds,
                $agreement->replaced?->versionId, $agreement->same?->versionId, array_map(fn (RuleInEffect $rule): ?string => $rule->versionId, $agreement->ended),
            ] : [], $this->agreements),
            $this->notes,
            array_map(fn (PreviewedCrossing $crossing): array => [$crossing->between, $crossing->acts], $this->crossings),
        ], JSON_THROW_ON_ERROR));
    }
}
