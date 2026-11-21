<?php

namespace App\Domain\Proposals\Commands\AgreeRule;

use App\Domain\Actions\Actions;
use App\Domain\Actions\Actor;
use App\Domain\Actions\PayloadFields;
use App\Domain\Actions\Rejection;
use App\Domain\Actions\Result;
use App\Domain\Proposals\Commands\ApprovedCommand;
use App\Domain\Proposals\Commands\ComposesText;
use App\Domain\Proposals\Subjects\SubjectRef;
use App\Domain\Rules\Actions\AgreeRule;
use App\Domain\Rules\RuleOrigin;
use App\Support\Tenancy\CompanyContext;
use Illuminate\Database\Eloquent\ModelNotFoundException;

/**
 * Řemeslník potvrdil dohodu, kterou mu Bára navrhla z jeho věty (`propose_rule`, #261): po „ano“
 * se zapíše {@see AgreeRule} za řemeslníka, který souhlasil, s původem `sentence` a odkazem na
 * návrh. Dohoda tak vznikne jen od řemeslníka; parťák ji sám nezapíše nikdy (třída rizika „vždy
 * na potvrzení“).
 *
 * Text karty skládá ze vstupu ({@see ComposesText}): kanonická věta a pro koho dohoda platí, jméno
 * z databáze. Karta tak nemůže říkat jinou dohodu nebo jiného člověka, než jaké se zapíšou. Vstup,
 * který by zápis odmítl (neznámý druh, rozsah, na kterém druh platit nemůže, cizí člověk), návrh
 * nezaloží. Dohoda je firmy, ne subjektu návrhu, proto subjekt neřeší.
 */
final readonly class AgreeRuleCommand implements ComposesText
{
    public const string NAME = 'agree_rule';

    /** Karta: věta dohody a pro koho platí. */
    private const string CARD = 'Mám se tím řídit? „%s“ Platí pro: %s.';

    public function __construct(private Actions $actions) {}

    public function name(): string
    {
        return self::NAME;
    }

    public function text(array $input): ?string
    {
        try {
            $described = self::rule($input)->describe(CompanyContext::active());
        } catch (Rejection|ModelNotFoundException) {
            return null;
        }

        return sprintf(self::CARD, $described['sentence'], $described['scope']);
    }

    public function validate(array $input, SubjectRef $subject): void
    {
        PayloadFields::only($input, ['kind', 'scope_type', 'sentence'], ['scope_id'], 'invalid_payload');
        PayloadFields::text($input, 'kind', 'invalid_payload');
        PayloadFields::text($input, 'scope_type', 'invalid_payload');
        PayloadFields::text($input, 'sentence', 'invalid_payload');
        if (array_key_exists('scope_id', $input)) {
            PayloadFields::text($input, 'scope_id', 'invalid_payload');
        }
        try {
            self::rule($input)->describe(CompanyContext::active());
        } catch (ModelNotFoundException) {
            throw new Rejection('invalid_payload', 'Pro koho dohoda platí, ve firmě není; pošli ID člověka nebo zakázky z výsledku jiného nástroje.');
        }
    }

    public function requiresSignature(): bool
    {
        return false;
    }

    public function actor(ApprovedCommand $command): Actor
    {
        return Actor::tradesman($command->companyId, $command->approvedBy);
    }

    public function execute(Actor $actor, ApprovedCommand $command): Result
    {
        return $this->actions->run($actor, self::rule($command->input, $command->proposalId), $command->idempotencyKey);
    }

    /**
     * Dohoda ze vstupu, který ověřilo {@see validate()} při vzniku návrhu.
     *
     * @param  array<string, mixed>  $input
     */
    private static function rule(array $input, ?string $proposalId = null): AgreeRule
    {
        $text = fn (string $field): ?string => is_string($input[$field] ?? null) ? $input[$field] : null;

        return new AgreeRule(
            (string) $text('kind'),
            (string) $text('scope_type'),
            $text('scope_id'),
            (string) $text('sentence'),
            RuleOrigin::Sentence->value,
            originRef: $proposalId,
        );
    }
}
