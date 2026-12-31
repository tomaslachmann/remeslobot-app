<?php

namespace App\Domain\Assistant\Tools\ProposeRule;

use App\Domain\Actions\Rejection;
use App\Domain\Assistant\Tools\CommandCards\CommandCards;
use App\Domain\Assistant\Tools\SearchRecords\SearchRecordsTool;
use App\Domain\Assistant\Tools\SourcedResult;
use App\Domain\Assistant\Tools\ToolOutcome;
use App\Domain\Company\Company;
use App\Domain\Drawer\Records\RecordAddress;
use App\Domain\Proposals\Commands\AgreeRule\AgreeRuleCommand;
use App\Domain\Proposals\Subjects\SubjectRef;
use App\Domain\Rules\Authorization\Crossings;
use App\Domain\Rules\Preview\AgreementPreview;
use App\Domain\Rules\Preview\PreviewedAgreement;
use App\Domain\Rules\RuleInEffect;
use App\Domain\Rules\RulesInEffect;
use App\Domain\Rules\Scopes\ScopeType;
use App\Domain\Rules\Scopes\ScopeTypes;
use App\Support\Time\IsoTimeRange;
use Closure;
use Illuminate\Database\Eloquent\ModelNotFoundException;

/**
 * Rozsahy návrhu dohody (`propose_rule`): které Bára smí nabídnout, rozsah z jejího vstupu, co na rozsahu už platí
 * a proč rozsah neprošel. Jedno místo pro kartu z věty řemeslníka i pro kartu `learning` (#1214).
 */
final readonly class RuleScopes
{
    /**
     * Návrh, který by nic nezměnil, kartu nezaloží (živé ověření 5. 12. 2026: Bára slibovala, že bude posílat bez
     * potvrzení). TODO(#746): změna textu pro model bez evalu.
     */
    public const string NO_CHANGE = 'Nic se nenavrhlo, protože by se nic nezměnilo: %s. '
        .'Karty ke schválení proto zůstávají jako dosud. '
        .'Řekni mu to na rovinu a netvrď, že od teď budeš něco dělat jinak nebo bez jeho souhlasu.';

    /** TODO(#746): změna textu pro model bez evalu. */
    private const string NOTHING_TO_CHANGE = 'žádná dohoda, kterou by změnila, pro ten rozsah neplatí ani nečeká na kartě; stejně se chováš i bez ní';

    public function __construct(private ScopeTypes $scopes, private Crossings $crossings) {}

    /**
     * Proč by dohoda `$agreement` nic nezměnila ({@see self::NO_CHANGE}), nebo `null`. Rozhoduje výsledné chování
     * ({@see Crossings::changesNothing()}); kdo něco nahrazuje nebo ukončí, něco mění vždy (review #1783 S1). Návrh, který
     * by něco změnil až na kartě čekající na subjektu tahu `$subject`, zbytečný není (zákaz z téhož tahu jde výjimkou
     * zrušit, review #1783 B1). Ve firmě z kontextu.
     *
     * @param  Closure(array<string, mixed>): AgreementPreview  $preview  náhled karty dohody z jejího vstupu
     *
     * @param-immediately-invoked-callable $preview
     *
     * @throws Rejection dohodu by nešlo zapsat
     */
    public function noChange(PreviewedAgreement $agreement, SubjectRef $subject, Closure $preview): ?ToolOutcome
    {
        $same = $agreement->same;
        $rules = app(RulesInEffect::class);
        if ($agreement->replaced !== null || $agreement->ended !== [] || ! $this->crossings->changesNothing($agreement->rule, $rules, $same)) {
            return null;
        }
        if ($same !== null) {
            return new ToolOutcome(sprintf(self::NO_CHANGE, "stejná dohoda už platí: „{$same->sentence}“"));
        }

        return $this->crossings->changesNothing($agreement->rule, $this->withPending($rules, $subject, $preview), null) ? new ToolOutcome(sprintf(self::NO_CHANGE, self::NOTHING_TO_CHANGE)) : null;
    }

    /**
     * Dohody `$rules`, jako by platily i ty, které na subjektu `$subject` teprve čekají na kartě. Slouží jen k poznání
     * zbytečného návrhu; do náhledu, ze kterého karta slibuje, co Bára smí, nepatří: řemeslník ji může zamítnout. Kartu,
     * která už zapsat nejde (vymazaný člověk), vynechá.
     *
     * @param  Closure(array<string, mixed>): AgreementPreview  $preview
     *
     * @param-immediately-invoked-callable $preview
     */
    private function withPending(RulesInEffect $rules, SubjectRef $subject, Closure $preview): RulesInEffect
    {
        foreach (CommandCards::pending($subject, AgreeRuleCommand::NAME, []) as $card) {
            /** @var array<string, mixed> $input */
            $input = (array) data_get($card->payload, 'command.input', []);
            try {
                $rules = $rules->assuming($preview($input)->agreements[0]->rule);
            } catch (Rejection|ModelNotFoundException) {
                continue;
            }
        }

        return $rules;
    }

    /**
     * Rozsahy, které Bára smí navrhnout: jen ty, jejichž členy kód počítá.
     *
     * @return list<ScopeType>
     */
    public function offered(): array
    {
        return array_values(array_filter($this->scopes->all(), fn (ScopeType $scope) => $scope->countsMembers()));
    }

    /**
     * Nabízený rozsah `$name` s ID z adresy, jak ji Bára viděla u řádku (`people/…`); jinak chyba pro Báru.
     *
     * @return array{ScopeType, string}|ToolOutcome
     */
    public function resolve(string $name, string $value): array|ToolOutcome
    {
        $scope = array_find($this->offered(), fn (ScopeType $scope) => $scope->name() === $name);
        if ($scope === null) {
            return ToolOutcome::error(ProposeRuleTool::NOT_PROPOSED.'takový rozsah dohody zatím nenabízíš, vyber ze scope.');
        }
        $value = trim($value);
        $recordKind = $scope->recordKind();
        $scopeId = $recordKind === null || ! str_contains($value, '/') ? $value : RecordAddress::idOf($value, $recordKind);

        return $scopeId === null
            ? ToolOutcome::error(ProposeRuleTool::NOT_PROPOSED."u {$name} pošli ID nebo adresu ".(string) $recordKind.'/… z výsledku jiného nástroje.')
            : [$scope, $scopeId];
    }

    /** Proč dohoda na rozsahu `$scope` neprošla ověřením příkazu; u člověka nebo zakázky mimo firmu i kudy ID najít. */
    public function refusal(Rejection $rejection, ScopeType $scope): ToolOutcome
    {
        return $rejection->reasonCode === AgreeRuleCommand::SCOPE_NOT_FOUND
            ? $this->notFound($scope)
            : ToolOutcome::error(ProposeRuleTool::NOT_PROPOSED.$rejection->getMessage());
    }

    /** Člověk nebo zakázka rozsahu ve firmě není. */
    public function notFound(ScopeType $scope): ToolOutcome
    {
        return ToolOutcome::error(sprintf(ProposeRuleTool::FIND_SCOPE, SearchRecordsTool::NAME, (string) $scope->recordKind()));
    }

    /** {@see self::sameScope()} na kartě dohody: Bára rozhoduje jen o volných větách, ostatní nahrazení pozná server a karta ho řekne. */
    public function unclear(PreviewedAgreement $agreement, string $supersedes): ?ToolOutcome
    {
        return $agreement->kind->stacks() ? $this->sameScope($agreement, $supersedes) : null;
    }

    /**
     * Platné dohody, vedle kterých dohoda `$agreement` platit nemůže a návrh neřekl, kterou nahrazuje
     * ({@see PreviewedAgreement::$replaceable}), s ID a začátkem platnosti pro Báru; `null`, když není co ukázat. Odporující
     * dohody ukončí zápis sám a karta je řekne, volbou modelu nejsou (review #1431 kolo 2 S1). S `none` výpis jen u druhu,
     * který se nesčítá: karta `learning` jeho nahrazení nepozná, na kartě dohody ho řekne server ({@see self::unclear()}).
     */
    public function sameScope(PreviewedAgreement $agreement, string $supersedes): ?ToolOutcome
    {
        $stacks = $agreement->kind->stacks();
        if ($agreement->replaceable === [] || ($supersedes !== '' && $stacks)) {
            return null;
        }
        $timezone = Company::current()->timezone;
        $inForce = array_map(fn (RuleInEffect $rule) => [
            'id' => $rule->versionId,
            'sentence' => $rule->sentence,
            'valid_from' => $rule->validFrom === null ? null : IsoTimeRange::instantIn($rule->validFrom, $timezone),
        ], $agreement->replaceable);

        return new ToolOutcome(SourcedResult::of(ProposeRuleTool::NAME, ['in_force' => $inForce])->text."\n\n".($stacks ? ProposeRuleTool::SAME_SCOPE : ProposeRuleTool::SAME_SCOPE_SINGLE));
    }
}
