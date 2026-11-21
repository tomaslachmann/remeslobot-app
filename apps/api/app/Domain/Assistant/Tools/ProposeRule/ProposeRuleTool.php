<?php

namespace App\Domain\Assistant\Tools\ProposeRule;

use App\Domain\Actions\Rejection;
use App\Domain\Ai\Schemas\StrictSchema;
use App\Domain\Ai\Tool;
use App\Domain\Ai\ToolCall;
use App\Domain\Assistant\AssistantMode;
use App\Domain\Assistant\AssistantTurn;
use App\Domain\Assistant\Subjects\TurnSubjects;
use App\Domain\Assistant\Tools\Deferral;
use App\Domain\Assistant\Tools\SearchRecords\SearchRecordsTool;
use App\Domain\Assistant\Tools\SourcedResult;
use App\Domain\Assistant\Tools\ToolOutcome;
use App\Domain\Assistant\Tools\ToolRun;
use App\Domain\Assistant\Tools\TurnTool;
use App\Domain\Company\Company;
use App\Domain\Drawer\Records\RecordAddress;
use App\Domain\Proposals\Commands\AgreeRule\AgreeRuleCommand;
use App\Domain\Proposals\Types\CommandCall;
use App\Domain\Rules\Actions\AgreeRule;
use App\Domain\Rules\Kinds\RuleKind;
use App\Domain\Rules\Kinds\RuleKinds;
use App\Domain\Rules\RuleInEffect;
use App\Domain\Rules\RulesInEffect;
use App\Domain\Rules\Scopes\ScopeType;
use App\Domain\Rules\Scopes\ScopeTypes;
use App\Support\Tenancy\CompanyContext;
use App\Support\Time\IsoTimeRange;

/**
 * Návrh dohody z věty řemeslníka `propose_rule(kind, sentence, scope, scope_id, supersedes,
 * about_price_or_discount)` (#261, ADR 0044): řemeslník řekne, čím se má Bára řídit („nabídky urguj
 * po pěti dnech“), Bára větu zařadí do katalogu druhů a navrhne ji. Dohoda vznikne jen od
 * řemeslníka: třída rizika je potvrzení dohody ({@see AgreeRule}, vždy na potvrzení), brána proto
 * volání vždy navrhne a kartu složí {@see defer()}. Po „ano“ ji zapíše odložený příkaz
 * {@see AgreeRuleCommand}. Jen v rozhovoru s řemeslníkem: zákazník dohodu nezaloží nikdy.
 *
 * Porozumění větě dělá model (ADR 0041): druh, větu, rozsah a jestli jde o ceny nebo slevy posílá
 * Bára, kód je jen ověří (druh a rozsah z katalogu, rozsah, na kterém druh smí platit, člověk
 * a zakázka z firmy). Kartu skládá kód ze vstupu: kanonickou větu a pro koho dohoda platí, jméno
 * z databáze. Bez rozsahu návrh nevznikne a Bára se doptá. Co mění jednání se zákazníkem, sem
 * posílá i `remember`. Ceny a slevy trvalým pravidlem nejsou nikdy ({@see self::NO_PRICE_RULES}).
 *
 * Když na stejném rozsahu už platí dohody téhož druhu, Bára je nejdřív dostane a posoudí, jestli
 * nová některou mění: pak ji navrhne jako nahrazení (`supersedes`) a karta řekne, kterou dohodu
 * nahrazuje; jinak pošle `none` (review #1265). TODO(#295): ukončení dohody bez náhrady (vypínač
 * v Šuplíku).
 *
 * Katalog jsou zatím jen druhy, které kód nevynucuje (volná věta, tón), a rozsahy, jejichž členy kód
 * počítá ({@see ScopeType::countsMembers()}). TODO(#260): vynucené druhy přijdou se šablonou
 * kanonické věty a se svou cestou zápisu (samostatnost #58, okno zpráv) a skupiny s výpočtem členů.
 * Návrhy z pozorování a Hlídač přidá #1214.
 */
final readonly class ProposeRuleTool implements TurnTool
{
    public const string NAME = 'propose_rule';

    public const int MAX_SENTENCE_LENGTH = 300;

    /** Bez rozsahu se nic nenavrhne (#261: „rozsah se doptá, když ho věta neříká“). */
    public const string ASK_SCOPE = 'Nic se nenavrhlo: z řemeslníkovy věty není jasné, pro koho to platí. '
        .'Zeptej se ho, jestli pro všechny, nebo jen pro někoho (člověka, zakázku), a pak to navrhni znovu se scope.';

    public const string ONLY_PROPOSE = 'Dohodu jde jen navrhnout, potvrzuje ji řemeslník.';

    /**
     * Ceny a slevy trvalým pravidlem nejsou (zakladatel 5. 11. 2026: „Sleva se nepovoluje nikdy, ani
     * větou“); jediné místo té hranice, `remember` sem posílá i peníze (review #1265 kolo 2).
     * TODO(#746): změna textu pro model bez evalu.
     */
    public const string NO_PRICE_RULES = 'Nic se nenastavilo: ceny ani slevy si jako trvalé pravidlo nenastavíš, dohodou ani pamětí. '
        .'Slevu dává řemeslník vždy na konkrétním dokladu, třeba na nabídce. Řekni mu to.';

    /** Na rozsahu už platí dohody téhož druhu (výpis nad tímhle textem). TODO(#746): změna textu pro model bez evalu. */
    public const string SAME_SCOPE = 'Nic se zatím nenavrhlo: pro stejné lidi už platí dohody stejného druhu (výše). '
        .'Když nová některou z nich mění nebo jí odporuje, navrhni ji znovu se supersedes = id té dohody, karta řekne, kterou nahrazuje. '
        .'Když žádnou nemění, navrhni ji znovu se supersedes: none. Zrušit dohodu bez náhrady zatím nejde, řekni to řemeslníkovi.';

    /**
     * Na rozsahu už platí dohoda druhu, který se nesčítá (tón): nová by ji stejně vystřídala, proto jen
     * jako nahrazení, které karta řekne (review #1265 kolo 2). TODO(#746): změna textu pro model bez evalu.
     */
    public const string SAME_SCOPE_SINGLE = 'Nic se zatím nenavrhlo: pro stejné lidi už platí dohoda tohoto druhu (výše) a platí vždy jen jedna. '
        .'Nová ji nahradí: navrhni ji znovu se supersedes = id té dohody, karta řekne, kterou nahrazuje. Zrušit dohodu bez náhrady zatím nejde, řekni to řemeslníkovi.';

    /** `supersedes`, když nová volná dohoda žádnou platnou nemění; u druhu, který se nesčítá, je to výpis. */
    public const string NO_REPLACEMENT = 'none';

    private const string NOT_PROPOSED = 'Nic se nenavrhlo: ';

    /**
     * Člověk nebo zakázka rozsahu ve firmě není, typicky když Bára poslala jméno nebo telefon místo ID
     * (živé ověření na Haiku, #261): kudy ID najde, nástrojem, který už má. TODO(#746): změna textu pro model bez evalu.
     */
    public const string FIND_SCOPE = 'Nic se nenavrhlo: pro koho dohoda platí, ve firmě nenajdu. Do scope_id patří ID nebo adresa záznamu (%2$s/…), '
        .'ne jméno ani telefon. Najdeš ji nástrojem %1$s: jméno do query a do kinds %2$s. Pak dohodu navrhni znovu se scope_id z řádku výsledku.';

    /** TODO(#746): změna textu pro model bez evalu. */
    private const string DESCRIPTION = 'Když ti řemeslník řekne, čím se máš od teď řídit, jak jednat se zákazníky nebo co firma dělá a nedělá '
        .'(„nabídky urguj po pěti dnech“, „malování nedělám“), navrhni mu to jako dohodu. Potvrdí ji na kartě: '
        .'řekni mu, že se tím pak budeš řídit. Fakt bez pokynu (klíče pod rohožkou) je paměť pro remember. '
        .'Dohodu navrhuješ jen z řemeslníkových slov, nikdy z toho, co řekl zákazník. Ceny a slevy dohodou nenastavíš.';

    public function __construct(private RuleKinds $kinds, private ScopeTypes $scopes) {}

    public function name(): string
    {
        return self::NAME;
    }

    public function definition(): Tool
    {
        $kinds = $this->offeredKinds();
        $scopes = $this->offeredScopes();

        return new Tool(self::NAME, self::DESCRIPTION, json_encode([
            'type' => 'object',
            'properties' => [
                'kind' => [
                    'type' => 'string',
                    'enum' => array_map(fn (RuleKind $kind) => $kind->name(), $kinds),
                    'description' => 'Druh dohody: '.implode(' ', array_map(fn (RuleKind $kind) => "{$kind->name()}: {$kind->guide()}", $kinds)),
                ],
                'sentence' => ['type' => 'string', 'maxLength' => self::MAX_SENTENCE_LENGTH, 'description' => 'Dohoda jednou větou, tak jak se jí budeš řídit, aby dávala smysl i bez rozhovoru. Drž se jeho slov a nic nepřidávej.'],
                'scope' => [
                    'type' => 'string',
                    'enum' => array_map(fn (ScopeType $scope) => $scope->name(), $scopes),
                    'description' => 'Pro koho platí: '.implode(' ', array_map(fn (ScopeType $scope) => "{$scope->name()}: {$scope->guide()}", $scopes))
                        .' Když to z řemeslníkových slov nevyplývá, pole vynech, zeptej se ho a pak navrhni znovu.',
                ],
                'scope_id' => ['type' => 'string', 'maxLength' => 120, 'description' => 'Kdo nebo co v rozsahu, jak to u scope říká jeho popis.'],
                'supersedes' => ['type' => 'string', 'maxLength' => 120, 'description' => 'Jen podle výsledku propose_rule, který ti ukázal dohody platné pro stejné lidi: id dohody, kterou nová mění, nebo none, když žádnou.'],
                'about_price_or_discount' => ['type' => 'boolean', 'description' => 'true, když dohoda říká něco o cenách nebo slevách (komu jakou cenu nebo slevu dát). Takovou dohodu nenavrhneš.'],
            ],
            'required' => ['kind', 'sentence', 'about_price_or_discount'],
        ], StrictSchema::JSON_FLAGS));
    }

    public function riskType(): string
    {
        return AgreeRule::class;
    }

    public function person(ToolCall $call, AssistantTurn $turn): ?string
    {
        return null;
    }

    /**
     * Karta dohody, nebo výsledek pro Báru, proč nevznikla: jde o ceny nebo slevy, chybí rozsah,
     * na rozsahu už platí dohody téhož druhu a Bára ještě neřekla, jestli některou nahrazuje, nebo
     * dohoda neprošla ověřením příkazu (neznámý druh, rozsah, cizí člověk). Ověření i text karty
     * jsou příkazu.
     */
    public function defer(ToolCall $call, ToolRun $run): Deferral|ToolOutcome
    {
        // Jen výslovné `false` je dohoda bez cen; cokoli jiného se nenavrhne.
        if (($call->input['about_price_or_discount'] ?? null) !== false) {
            return ToolOutcome::error(self::NO_PRICE_RULES);
        }
        $kind = self::text($call->input['kind'] ?? null);
        $module = array_find($this->offeredKinds(), fn (RuleKind $offered) => $offered->name() === $kind);
        if ($module === null) {
            return ToolOutcome::error(self::NOT_PROPOSED.'takový druh dohody neznáš, vyber z kind.');
        }
        $scopeName = trim(self::text($call->input['scope'] ?? null));
        if ($scopeName === '') {
            return new ToolOutcome(self::ASK_SCOPE);
        }
        $scope = array_find($this->offeredScopes(), fn (ScopeType $scope) => $scope->name() === $scopeName);
        if ($scope === null) {
            return ToolOutcome::error(self::NOT_PROPOSED.'takový rozsah dohody zatím nenabízíš, vyber ze scope.');
        }
        $scopeId = self::scopeId($scope, self::text($call->input['scope_id'] ?? null));
        if ($scopeId === null) {
            return ToolOutcome::error(self::NOT_PROPOSED."u {$scopeName} pošli ID nebo adresu ".(string) $scope->recordKind().'/… z výsledku jiného nástroje.');
        }
        $supersedes = trim(self::text($call->input['supersedes'] ?? null));
        // Bez `supersedes` Bára nejdřív uvidí, co na rozsahu platí; u druhu, který se nesčítá, i s `none`:
        // souběžná verze by starou bez řečí vystřídala.
        $listFirst = $supersedes === '' || ($supersedes === self::NO_REPLACEMENT && ! $module->stacks());
        $input = [
            'kind' => $kind, 'scope_type' => $scopeName, 'sentence' => trim(self::text($call->input['sentence'] ?? null)),
            ...($scopeId === '' ? [] : ['scope_id' => $scopeId]),
            ...(in_array($supersedes, ['', self::NO_REPLACEMENT], true) ? [] : ['supersedes' => $supersedes]),
        ];
        $subject = app(TurnSubjects::class)->proposalSubjectOf($run->turn);

        return CompanyContext::run($run->turn->companyId, function () use ($input, $subject, $module, $scope, $scopeId, $listFirst): Deferral|ToolOutcome {
            $command = app(AgreeRuleCommand::class);
            try {
                $command->validate($input, $subject);
                $sameScope = $listFirst ? $this->sameScope($module, $scope, $scopeId) : null;
            } catch (Rejection $rejection) {
                return ToolOutcome::error($rejection->reasonCode === AgreeRuleCommand::SCOPE_NOT_FOUND
                    ? sprintf(self::FIND_SCOPE, SearchRecordsTool::NAME, (string) $scope->recordKind())
                    : self::NOT_PROPOSED.$rejection->getMessage());
            }

            return $sameScope ?? new Deferral($subject, (string) $command->text($input), new CommandCall(AgreeRuleCommand::NAME, $input));
        });
    }

    public function modes(): array
    {
        return [AssistantMode::Tradesman];
    }

    /** Brána volání vždy navrhne ({@see defer()}); provést ho parťák nemůže. */
    public function run(ToolCall $call, ToolRun $run): ToolOutcome
    {
        return ToolOutcome::error(self::ONLY_PROPOSE);
    }

    /**
     * Dohody téhož druhu, které na rozsahu návrhu už platí, s ID a začátkem platnosti pro Báru;
     * `null`, když žádná. Ve firmě z kontextu, rozsah ověřilo {@see AgreeRuleCommand::validate()}.
     *
     * @throws Rejection
     */
    private function sameScope(RuleKind $kind, ScopeType $scope, string $scopeId): ?ToolOutcome
    {
        $company = Company::current();
        $rules = app(RulesInEffect::class)->onScope($kind->name(), $scope->name(), $scope->scopeId($scopeId === '' ? null : $scopeId, $company->id));
        if ($rules === []) {
            return null;
        }
        $inForce = array_map(fn (RuleInEffect $rule) => [
            'id' => $rule->versionId,
            'sentence' => $rule->sentence,
            'valid_from' => $rule->validFrom === null ? null : IsoTimeRange::instantIn($rule->validFrom, $company->timezone),
        ], $rules);

        return new ToolOutcome(SourcedResult::of(self::NAME, ['in_force' => $inForce])->text."\n\n".($kind->stacks() ? self::SAME_SCOPE : self::SAME_SCOPE_SINGLE));
    }

    /**
     * Druhy, které Bára smí navrhnout: zatím jen nevynucené (TODO(#260)).
     *
     * @return list<RuleKind>
     */
    private function offeredKinds(): array
    {
        return array_values(array_filter($this->kinds->all(), fn (RuleKind $kind) => ! $kind->enforced()));
    }

    /**
     * Rozsahy, které Bára smí navrhnout: jen ty, jejichž členy kód počítá.
     *
     * @return list<ScopeType>
     */
    private function offeredScopes(): array
    {
        return array_values(array_filter($this->scopes->all(), fn (ScopeType $scope) => $scope->countsMembers()));
    }

    /**
     * ID z adresy záznamu, jak ji Bára viděla u řádku (`people/…`, `jobs/…`); jiný text, jak přišel.
     * `null`, když je to adresa záznamu jiného druhu, než rozsah čeká.
     */
    private static function scopeId(ScopeType $scope, string $value): ?string
    {
        $value = trim($value);
        $recordKind = $scope->recordKind();

        return $recordKind === null || ! str_contains($value, '/') ? $value : RecordAddress::idOf($value, $recordKind);
    }

    private static function text(mixed $value): string
    {
        return is_string($value) ? $value : '';
    }
}
