<?php

namespace App\Domain\Assistant\Tools\ProposeRule;

use App\Domain\Actions\Rejection;
use App\Domain\Ai\ToolCall;
use App\Domain\Assistant\Subjects\TurnSubjects;
use App\Domain\Assistant\Tools\CommandCards\CommandCards;
use App\Domain\Assistant\Tools\Deferral;
use App\Domain\Assistant\Tools\ToolOutcome;
use App\Domain\Assistant\Tools\ToolRun;
use App\Domain\Assistant\Tools\WithdrawProposal\WithdrawProposalTool;
use App\Domain\Proposals\Commands\AgreeRules\AgreeRulesCommand;
use App\Domain\Proposals\Proposal;
use App\Domain\Proposals\Subjects\SubjectRef;
use App\Domain\Proposals\Types\CommandCall;
use App\Domain\Rules\Combined\CombinedAgreements;
use App\Domain\Rules\Combined\CombinedPart;
use App\Domain\Rules\Kinds\AgreementRelation;
use App\Domain\Rules\Kinds\RuleKind;
use App\Domain\Rules\Kinds\RuleKinds;
use App\Domain\Rules\Scopes\ScopeType;
use App\Support\Tenancy\CompanyContext;
use Closure;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Support\Collection;

/**
 * Víc dohod z jedné věty řemeslníka (`propose_rule` s polem `also`, #2538) na jedné kartě {@see AgreeRulesCommand}. Větu
 * na dohody dělí model (ADR 0041), kód každou ověří jako jedinou a kartu složí {@see AgreeRulesCommand::composed()}. Která
 * dohoda se nahrazuje, pozná server; Báry se ptá jen u volných vět, kde to jinak poznat nejde.
 */
final readonly class CombinedProposal
{
    /** TODO(#746): změna textu pro model bez evalu. */
    public const string GUIDE = 'Když jedna jeho věta znamená víc dohod („účetní to posílej sama a neotravuj mě s tím“ je activity, autonomy i notify), pošli je všechny jedním voláním: '
        .'první jako obvykle, další v also. Každá má vlastní scope, řekne-li to věta. Pošli i tu, která už platí, ať karta řekne celé chování. '
        .'Když takovou čekající kartu mění, pošli znovu všechny její dohody, jak je chce teď.';

    /** Volná dohoda, u které Bára ještě neřekla, jestli jinou nahrazuje: `%s` je výpis pro ni. TODO(#746): text pro model bez evalu. */
    private const string PART = 'U dohody „%s“: ';

    /** Skutečně nejednoznačný střet rozhoduje řemeslník na vlastní kartě (#2470). TODO(#746): text pro model bez evalu. */
    private const string CROSSES = 'Nic se zatím nenavrhlo: dohoda „%s“ se kříží s jinou platnou a řemeslník musí říct, co má platit. '
        .'Navrhni ji zvlášť, bez also, a ostatní dalším voláním. Řekni mu, že se na ni ptáš zvlášť.';

    /** TODO(#746): text pro model bez evalu. */
    private const string WAITS_COMBINED = 'Nic se nenavrhlo: na tuhle dohodu už čeká karta, na které je víc dohod (%s). '
        .'Pošli znovu všechny, jak je chce teď (první a ostatní v also), a karta se nahradí. Když chce jen tuhle jednu, tu kartu nejdřív stáhni nástrojem '.WithdrawProposalTool::NAME.'.';

    public function __construct(private RuleScopes $scopes, private RuleKinds $kinds, private AgreeRulesCommand $command, private CommandCards $cards) {}

    /**
     * Schéma pole `also`. Parametry nevyjmenovává, jsou stejné jako u hlavní dohody; ověří je druh.
     *
     * @param  list<RuleKind>  $kinds
     * @param  list<ScopeType>  $scopes
     * @return array<string, mixed>
     */
    public static function schema(array $kinds, array $scopes): array
    {
        return ['type' => 'array', 'maxItems' => CombinedAgreements::MAX_PARTS - 1, 'items' => [
            'type' => 'object',
            'properties' => [
                'kind' => ['type' => 'string', 'enum' => array_map(fn (RuleKind $kind): string => $kind->name(), $kinds)],
                'sentence' => ['type' => 'string', 'maxLength' => ProposeRuleTool::MAX_SENTENCE_LENGTH],
                'scope' => ['type' => 'string', 'enum' => array_map(fn (ScopeType $scope): string => $scope->name(), $scopes)],
                'scope_id' => ['type' => 'string', 'maxLength' => 120],
                'params' => ['type' => 'object'],
                'supersedes' => ['type' => 'string', 'maxLength' => 120],
            ],
            'required' => ['kind', 'sentence', 'scope'],
            'additionalProperties' => false,
        ], 'description' => 'Další dohody z téže řemeslníkovy věty; pole jako u první dohody.'];
    }

    /**
     * Další dohody volání tak, jak je model poslal.
     *
     * @return list<array<mixed>>
     */
    public static function also(ToolCall $call): array
    {
        $also = $call->input['also'] ?? null;

        return is_array($also) ? array_values(array_filter($also, is_array(...))) : [];
    }

    /**
     * Karta se všemi dohodami volání, nebo výsledek pro Báru, proč nevznikla.
     *
     * @param  list<RuleKind>  $offered  druhy, které Bára smí navrhnout
     */
    public function defer(ToolCall $call, ToolRun $run, array $offered): Deferral|ToolOutcome
    {
        $subject = app(TurnSubjects::class)->proposalSubjectOf($run->turn);

        return CompanyContext::run($run->turn->companyId, function () use ($call, $offered, $subject): Deferral|ToolOutcome {
            $parts = [];
            foreach ([$call->input, ...self::also($call)] as $given) {
                $part = $this->part($given, $offered);
                if ($part instanceof ToolOutcome) {
                    $sentence = is_string($given['sentence'] ?? null) ? $given['sentence'] : '';

                    return $part->saying(sprintf(self::PART, $sentence).$part->text);
                }
                $parts[] = $part;
            }

            return $this->card($parts, $subject);
        });
    }

    /**
     * @param  array<mixed>  $given
     * @param  list<RuleKind>  $offered
     */
    private function part(array $given, array $offered): SentenceAgreement|ToolOutcome
    {
        $kind = array_find($offered, fn (RuleKind $kind): bool => $kind->name() === ($given['kind'] ?? null));
        if ($kind === null) {
            return ToolOutcome::error(ProposeRuleTool::NOT_PROPOSED.'takový druh dohody neznáš, vyber z kind.');
        }
        $part = SentenceAgreement::of($given, $kind, $this->scopes);
        if ($part instanceof ToolOutcome) {
            return $part;
        }
        try {
            return ($kind->stacks() ? $this->scopes->sameScope($kind, $part->scope, $part->scopeId, $part->params, $part->supersedes) : null) ?? $part;
        } catch (Rejection $rejection) {
            return $this->scopes->refusal($rejection, $part->scope);
        } catch (ModelNotFoundException) {
            return $this->scopes->notFound($part->scope);
        }
    }

    /** @param  non-empty-list<SentenceAgreement>  $parts */
    private function card(array $parts, SubjectRef $subject): Deferral|ToolOutcome
    {
        try {
            [$card, $input] = $this->command->composed(array_map(fn (SentenceAgreement $part): array => $part->input, $parts));
        } catch (Rejection $rejection) {
            return ToolOutcome::error(ProposeRuleTool::NOT_PROPOSED.$rejection->getMessage());
        } catch (ModelNotFoundException) {
            return $this->scopes->notFound((array_find($parts, fn (SentenceAgreement $part): bool => $part->scope->recordKind() !== null) ?? $parts[0])->scope);
        }
        $crossing = array_find($card->parts, fn (CombinedPart $part): bool => $part->crosses);
        if ($crossing !== null) {
            return new ToolOutcome(sprintf(self::CROSSES, $crossing->rule->canonicalSentence));
        }
        if ($card->optional() === []) {
            return new ToolOutcome(sprintf(RuleScopes::NO_CHANGE, 'všechno z toho už platí: '.implode(' ', array_map(fn (CombinedPart $part): string => "„{$part->says}“", $card->parts))));
        }

        return new Deferral($subject, (string) $this->command->text($input), new CommandCall(AgreeRulesCommand::NAME, $input));
    }

    /**
     * Karta `$card` ({@see self::defer()}); čekající kartu o téže věci nahradí.
     *
     * @param  Closure(): (Deferral|ToolOutcome)  $card
     */
    public function raise(ToolCall $call, ToolRun $run, Closure $card): ToolOutcome
    {
        return $this->cards->raise($call, $run, $card, ProposeRuleTool::NOT_RAISED, $this->replacedBy(...), cardInResult: true);
    }

    /**
     * Čekající karty s víc dohodami na subjektu karty `$card`, které mluví o některé z jejích dohod: nová je nahradí.
     *
     * @return Collection<int, Proposal>
     */
    private function replacedBy(Deferral $card): Collection
    {
        /** @var list<array<string, mixed>> $parts */
        $parts = $card->command->name === AgreeRulesCommand::NAME ? $card->command->input['parts'] : [$card->command->input];

        return CommandCards::pending($card->subject, AgreeRulesCommand::NAME, [])
            ->filter(fn (Proposal $waiting): bool => array_any(self::waitingParts($waiting), fn (array $old): bool => array_any($parts, fn (array $new): bool => $this->sameMatter($new, $old))))->values();
    }

    /**
     * Proč se jediná dohoda `$single` nenavrhne: už o ní čeká karta s víc dohodami a její ostatní části by se ztratily.
     */
    public function waiting(SentenceAgreement $single, SubjectRef $subject): ?ToolOutcome
    {
        $waiting = $this->replacedBy(new Deferral($subject, '', new CommandCall(ProposeRuleTool::NAME, $single->input)))->last();

        return $waiting === null ? null
            : new ToolOutcome(sprintf(self::WAITS_COMBINED, implode(' ', array_map(fn (array $part): string => is_string($part['says'] ?? null) ? "„{$part['says']}“" : '', self::waitingParts($waiting)))))->waitingCard($waiting->id);
    }

    /** @return list<array<string, mixed>> */
    private static function waitingParts(Proposal $waiting): array
    {
        /** @var list<array<string, mixed>> */
        return array_values((array) data_get($waiting->payload, 'command.input.parts', []));
    }

    /**
     * Stejný druh na stejném rozsahu, z nichž jedna druhou nahrazuje nebo jí odporuje. Volné věty jen doslova stejné. Uložená
     * část, kterou dnešní druh nepřečte, o téže věci nemluví.
     *
     * @param  array<string, mixed>  $new
     * @param  array<string, mixed>  $old
     */
    private function sameMatter(array $new, array $old): bool
    {
        $scope = fn (array $part): string => strtolower(json_encode([$part['kind'], $part['scope_type'], $part['scope_id'] ?? null], JSON_THROW_ON_ERROR));
        if ($scope($new) !== $scope($old)) {
            return false;
        }
        try {
            $kind = $this->kinds->get(is_string($new['kind']) ? $new['kind'] : '');
            [$now, $before] = [$kind->params((array) ($new['params'] ?? [])), $kind->params((array) ($old['params'] ?? []))];
        } catch (Rejection) {
            return false;
        }

        return $kind->stacks()
            ? $new['sentence'] === $old['sentence']
            : AgreementRelation::between($kind, $now, $before) !== null || AgreementRelation::between($kind, $before, $now) !== null;
    }
}
