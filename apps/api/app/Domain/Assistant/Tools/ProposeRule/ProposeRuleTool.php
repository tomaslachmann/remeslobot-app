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
use App\Domain\Assistant\Tools\ToolOutcome;
use App\Domain\Assistant\Tools\ToolRun;
use App\Domain\Assistant\Tools\TurnTool;
use App\Domain\Drawer\Records\RecordAddress;
use App\Domain\People\Groups\PersonGroup;
use App\Domain\People\Roles\PersonRole;
use App\Domain\Proposals\Commands\AgreeRule\AgreeRuleCommand;
use App\Domain\Proposals\Types\CommandCall;
use App\Domain\Rules\Actions\AgreeRule;
use App\Domain\Rules\Kinds\RuleKind;
use App\Domain\Rules\Kinds\RuleKinds;
use App\Domain\Rules\Scopes\ScopeTypes;
use App\Support\Tenancy\CompanyContext;

/**
 * Návrh dohody z věty řemeslníka `propose_rule(kind, sentence, scope, scope_id)` (#261, ADR 0044):
 * řemeslník řekne, čím se má Bára řídit („nabídky urguj po pěti dnech“), Bára větu zařadí do
 * katalogu druhů a navrhne ji. Dohoda vznikne jen od řemeslníka: třída rizika je potvrzení
 * dohody ({@see AgreeRule}, vždy na potvrzení), brána proto volání vždy navrhne a kartu složí
 * {@see defer()}. Po „ano“ ji zapíše odložený příkaz {@see AgreeRuleCommand}. Jen v rozhovoru
 * s řemeslníkem: zákazník dohodu nezaloží nikdy.
 *
 * Porozumění větě dělá model (ADR 0041): druh, větu a rozsah posílá Bára, kód je jen ověří (druh
 * z katalogu, rozsah, na kterém druh smí platit, člověk a zakázka z firmy). Kartu skládá kód
 * ze vstupu: kanonickou větu a pro koho dohoda platí, jméno z databáze. Bez rozsahu návrh
 * nevznikne a Bára se doptá. Co mění jednání se zákazníkem, sem posílá i `remember`.
 *
 * Katalog jsou zatím jen druhy, které kód nevynucuje (volná věta, tón). TODO(#260): vynucené druhy
 * přijdou se šablonou kanonické věty a se svou cestou zápisu (samostatnost #58, okno zpráv).
 * TODO(#260): kdo patří do skupiny, kód zatím nepočítá, takže dohoda pro skupinu se uloží, ale nikoho
 * nepokryje, dokud to #260 nepřinese.
 * TODO(#262): nahrazení odporující dohody (`supersedes`) až Bára dohody uvidí s adresou v Šuplíku.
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

    private const string NOT_PROPOSED = 'Nic se nenavrhlo: ';

    /** TODO(#746): změna textu pro model bez evalu. */
    private const string DESCRIPTION = 'Když ti řemeslník řekne, čím se máš od teď řídit, jak jednat se zákazníky nebo co firma dělá a nedělá '
        .'(„nabídky urguj po pěti dnech“, „malování nedělám“), navrhni mu to jako dohodu. Potvrdí ji na kartě: '
        .'řekni mu, že se tím pak budeš řídit. Fakt bez pokynu (klíče pod rohožkou) je paměť pro remember. '
        .'Dohodu navrhuješ jen z řemeslníkových slov, nikdy z toho, co řekl zákazník. Ceny a slevy dohodou neslibuj.';

    public function __construct(private RuleKinds $kinds, private ScopeTypes $scopes) {}

    public function name(): string
    {
        return self::NAME;
    }

    public function definition(): Tool
    {
        $kinds = $this->offered();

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
                    'enum' => $this->scopes->names(),
                    'description' => 'Pro koho platí: company celá firma, person jeden člověk, job jedna zakázka, role všichni lidé s rolí, group skupina lidí. '
                        .'Když to z řemeslníkových slov nevyplývá, pole vynech, zeptej se ho a pak navrhni znovu.',
                ],
                'scope_id' => ['type' => 'string', 'maxLength' => 120, 'description' => 'U person ID nebo adresa člověka (people/…), u job zakázky (jobs/…) z výsledku jiného nástroje. '
                    .'U role jedna z: '.implode(', ', array_column(PersonRole::cases(), 'value')).'. U group jedna z: '.implode(', ', array_column(PersonGroup::cases(), 'value')).'. U company vynech.'],
            ],
            'required' => ['kind', 'sentence'],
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
     * Karta dohody, nebo výsledek pro Báru, proč nevznikla: chybí rozsah, nebo dohoda neprošla
     * ověřením příkazu (neznámý druh, rozsah, cizí člověk). Ověření i text karty jsou příkazu.
     */
    public function defer(ToolCall $call, ToolRun $run): Deferral|ToolOutcome
    {
        $kind = self::text($call->input['kind'] ?? null);
        if (! in_array($kind, array_map(fn (RuleKind $kind) => $kind->name(), $this->offered()), true)) {
            return ToolOutcome::error(self::NOT_PROPOSED.'takový druh dohody neznáš, vyber z kind.');
        }
        $scope = trim(self::text($call->input['scope'] ?? null));
        if ($scope === '') {
            return new ToolOutcome(self::ASK_SCOPE);
        }
        $scopeId = self::scopeId(self::text($call->input['scope_id'] ?? null));
        $input = ['kind' => $kind, 'scope_type' => $scope, 'sentence' => trim(self::text($call->input['sentence'] ?? null)), ...($scopeId === '' ? [] : ['scope_id' => $scopeId])];
        $subject = app(TurnSubjects::class)->proposalSubjectOf($run->turn);

        return CompanyContext::run($run->turn->companyId, function () use ($input, $subject): Deferral|ToolOutcome {
            $command = app(AgreeRuleCommand::class);
            try {
                $command->validate($input, $subject);
            } catch (Rejection $rejection) {
                return ToolOutcome::error(self::NOT_PROPOSED.$rejection->getMessage());
            }

            return new Deferral($subject, (string) $command->text($input), new CommandCall(AgreeRuleCommand::NAME, $input));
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
     * Druhy, které Bára smí navrhnout: zatím jen nevynucené (TODO(#260)).
     *
     * @return list<RuleKind>
     */
    private function offered(): array
    {
        return array_values(array_filter($this->kinds->all(), fn (RuleKind $kind) => ! $kind->enforced()));
    }

    /** ID z adresy záznamu (`people/…`, `jobs/…`), jak ji Bára viděla u řádku; jinak text, jak přišel. */
    private static function scopeId(string $value): string
    {
        $value = trim($value);
        if (! str_contains($value, '/')) {
            return $value;
        }
        try {
            return RecordAddress::parse($value)->id;
        } catch (Rejection) {
            return $value;
        }
    }

    private static function text(mixed $value): string
    {
        return is_string($value) ? $value : '';
    }
}
