<?php

namespace App\Domain\Proposals\Commands\AgreeRules;

use App\Domain\Actions\Actions;
use App\Domain\Actions\Actor;
use App\Domain\Actions\PayloadFields;
use App\Domain\Actions\Rejection;
use App\Domain\Actions\Result;
use App\Domain\Proposals\Commands\AgreeRule\AgreeRuleCommand;
use App\Domain\Proposals\Commands\ApprovedCommand;
use App\Domain\Proposals\Commands\ChoosesParts;
use App\Domain\Proposals\Commands\ComposesText;
use App\Domain\Proposals\Commands\ReportsOutcome;
use App\Domain\Proposals\Commands\SignsByContent;
use App\Domain\Proposals\Subjects\SubjectRef;
use App\Domain\Rooms\Outbound\Stops\StoppedQueue;
use App\Domain\Rules\Actions\AgreeRule;
use App\Domain\Rules\Actions\AgreeRules;
use App\Domain\Rules\Actions\AgreeSignedRule;
use App\Domain\Rules\Combined\CombinedAgreements;
use App\Domain\Rules\Combined\CombinedCard;
use App\Domain\Rules\Combined\CombinedPart;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Support\Arr;

/**
 * Víc dohod, které řemeslník řekl jednou větou, na jedné kartě (#2538): po „ano“ je zapíše {@see AgreeRules} všechny
 * vybrané, nebo žádnou. Každá část je dohoda ve tvaru příkazu {@see AgreeRuleCommand}, ověřuje a zapisuje se stejně.
 *
 * Vstup skládá {@see self::composed()} z částí a z platných dohod ({@see CombinedAgreements}): nese i to, co karta
 * ukazuje (věta, pro koho, co nahradí a ukončí, co už platí, upozornění a kdy platí), takže aplikace o dohodách nic
 * neví. Jiný vstup, než jaký by složil server, návrh nezaloží. Text je táž karta v řádcích, pro Báru a pro historii.
 *
 * @phpstan-import-type Note from CombinedCard
 */
final readonly class AgreeRulesCommand implements ChoosesParts, ComposesText, ReportsOutcome, SignsByContent
{
    public const string NAME = 'agree_rules';

    private const string CARD = 'Mám se tím řídit?';

    private const string REPLACES = 'Nahradí dosavadní dohodu „%s“';

    private const string ENDS = 'Ukončí dohodu „%s“';

    private const string FOR = 'Platí pro: %s.';

    private const string HOLDS = 'už platí';

    public function __construct(private Actions $actions, private CombinedAgreements $agreements) {}

    public function name(): string
    {
        return self::NAME;
    }

    /**
     * Vstup karty z částí ve tvaru vstupu {@see AgreeRuleCommand}. Ve firmě z kontextu.
     *
     * @param  list<array<string, mixed>>  $parts
     * @return array{CombinedCard, array<string, mixed>}
     *
     * @throws Rejection|ModelNotFoundException
     */
    public function composed(array $parts): array
    {
        $card = $this->agreements->of(array_map(fn (array $part): AgreeRule => AgreeRuleCommand::rule($part), $parts));

        return [$card, ['parts' => array_map(self::part(...), $card->parts), 'notes' => $card->notes, 'basis' => $card->basis()]];
    }

    /** @return array<string, mixed> */
    private static function part(CombinedPart $part): array
    {
        $rule = $part->rule;

        return [
            'kind' => $rule->kind, 'scope_type' => $rule->scopeType, 'sentence' => $rule->canonicalSentence,
            ...($rule->scopeId === null ? [] : ['scope_id' => $rule->scopeId]),
            ...($rule->params === [] ? [] : ['params' => $rule->params]),
            ...($rule->supersedes === null ? [] : ['supersedes' => $rule->supersedes]),
            ...($rule->ends === null || $rule->ends === [] ? [] : ['ends' => $rule->ends]),
            'says' => $part->says,
            'details' => array_values(array_filter([
                $part->replaces === null ? null : sprintf(self::REPLACES, $part->replaces),
                ...array_map(fn (string $sentence): string => sprintf(self::ENDS, $sentence), $part->endsSentences),
                $part->for === null ? null : sprintf(self::FOR, $part->for),
            ])),
            'holds' => $part->holds,
        ];
    }

    public function text(array $input): ?string
    {
        $parts = self::parts($input);
        if ($parts === []) {
            return null;
        }
        $lines = array_map(fn (array $part): string => '• '.implode(' ', [Arr::string($part, 'says'), ...array_filter(Arr::array($part, 'details'), is_string(...)), ...(($part['holds'] ?? false) === true ? ['('.self::HOLDS.')'] : [])]), $parts);
        $chosen = $this->choosable($input);
        /** @var list<Note> $notes */
        $notes = $input['notes'] ?? [];
        $shown = array_filter($notes, fn (array $note): bool => array_diff($note['with'], $chosen) === [] && array_intersect($note['without'], $chosen) === []);

        return implode("\n", [self::CARD, ...$lines, ...array_unique(array_column($shown, 'text'))]);
    }

    public function validate(array $input, SubjectRef $subject): void
    {
        PayloadFields::only($input, ['parts', 'notes', 'basis'], [], 'invalid_payload');
        $parts = self::parts($input);
        if (count($parts) < 2 || count($parts) > CombinedAgreements::MAX_PARTS) {
            throw new Rejection('invalid_payload', 'Karta nese dvě až '.CombinedAgreements::MAX_PARTS.' dohod.');
        }
        try {
            [$card, $composed] = $this->composed($parts);
        } catch (ModelNotFoundException) {
            throw new Rejection(AgreeRuleCommand::SCOPE_NOT_FOUND, 'Pro koho dohoda platí, ve firmě není; pošli ID člověka nebo zakázky z výsledku jiného nástroje.');
        }
        if ($composed != $input || $card->optional() === [] || array_any($card->parts, fn (CombinedPart $part): bool => $part->crosses)) {
            throw new Rejection('invalid_payload', 'Kartu dohod skládá server z platných dohod; tahle jim neodpovídá.');
        }
    }

    public function choosable(array $input): array
    {
        return array_keys(array_filter(self::parts($input), fn (array $part): bool => ($part['holds'] ?? null) === false));
    }

    /** Bez znalosti obsahu podpis nechce; podle obsahu rozhoduje {@see self::requiresSignatureFor()}. */
    public function requiresSignature(): bool
    {
        return false;
    }

    /** Stačí jedna část, která podpis chce. Vstup, který dohody nedá, ho chce taky (fail-closed). */
    public function requiresSignatureFor(array $input): bool
    {
        $parts = self::parts($input);
        try {
            return array_any($this->choosable($input), fn (int $i): bool => AgreeRuleCommand::rule($parts[$i])->needsSignature());
        } catch (Rejection) {
            return true;
        }
    }

    public function actor(ApprovedCommand $command): Actor
    {
        return Actor::tradesman($command->companyId, $command->approvedBy);
    }

    public function execute(Actor $actor, ApprovedCommand $command): Result
    {
        $rules = array_map(fn (array $part): AgreeRule => AgreeRuleCommand::rule($part, $command->proposalId), self::parts($command->input));
        /** @var list<int> $chosen ověřilo schválení */
        $chosen = $command->answer[self::ANSWER] ?? [];
        $agree = new AgreeRules($rules, $chosen, Arr::string($command->input, 'basis'));
        $action = $command->signature === null ? $agree : AgreeSignedRule::fromApproved($command, $agree);

        return $this->actions->run($actor, $action, $command->idempotencyKey, $command->signature);
    }

    /** Jako u jediné dohody: zprávy ve frontě, které nová dohoda zastaví ({@see AgreeRuleCommand::outcomeNote()}). */
    public function outcomeNote(Result $result): ?string
    {
        return app(StoppedQueue::class)->note();
    }

    /**
     * @param  array<string, mixed>  $input
     * @return list<array<string, mixed>>
     */
    private static function parts(array $input): array
    {
        $parts = $input['parts'] ?? null;

        /** @var list<array<string, mixed>> */
        return is_array($parts) && array_all($parts, fn (mixed $part): bool => is_array($part)) ? array_values($parts) : [];
    }
}
