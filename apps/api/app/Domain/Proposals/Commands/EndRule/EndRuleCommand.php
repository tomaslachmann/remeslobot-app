<?php

namespace App\Domain\Proposals\Commands\EndRule;

use App\Domain\Actions\Actions;
use App\Domain\Actions\Actor;
use App\Domain\Actions\PayloadFields;
use App\Domain\Actions\Rejection;
use App\Domain\Actions\Result;
use App\Domain\Proposals\Commands\ApprovedCommand;
use App\Domain\Proposals\Commands\ComposesText;
use App\Domain\Proposals\Subjects\SubjectRef;
use App\Domain\Rules\Actions\EndRule;
use App\Domain\Rules\Book\EndQuestion;
use App\Domain\Rules\Book\RuleBookEntry;
use Illuminate\Support\Arr;

/**
 * Řemeslník potvrdil, že se Bára dohodou už řídit nemá (#1616, zakladatel 25. 11. 2026: „Přes Báru (Doporučeno)“,
 * u karty „Vždy s potvrzením“): po „ano“ dohodu ukončí {@see EndRule} za řemeslníka, který souhlasil. Návrh zakládá
 * nástroj parťáka `end_rule`; parťák sám dohodu neukončí nikdy (třída rizika „vždy na potvrzení“, `tradesman_only`).
 *
 * Vstup je ID platné verze (`rule_version_id`), tedy i očekávaná verze: dohodu, která mezitím skončila nebo ji
 * nahradila jiná, návrh nezaloží a schválená karta neprojde (`rule_version_not_current`), nic se nezapíše. Text karty skládá
 * ze vstupu ({@see ComposesText}) stejnou otázkou, jakou položí vypínač v Šuplíku ({@see EndQuestion}). Dohoda je firmy, ne subjektu návrhu.
 */
final readonly class EndRuleCommand implements ComposesText
{
    public const string NAME = 'end_rule';

    public function __construct(private Actions $actions, private EndQuestion $question) {}

    public function name(): string
    {
        return self::NAME;
    }

    public function text(array $input): ?string
    {
        try {
            return $this->question->text($this->entry($input));
        } catch (Rejection) {
            return null;
        }
    }

    public function validate(array $input, SubjectRef $subject): void
    {
        PayloadFields::only($input, ['rule_version_id'], [], 'invalid_payload');
        $this->entry($input);
    }

    /**
     * Platná dohoda firmy, kterou vstup ukončuje; ve firmě z kontextu.
     *
     * @param  array<string, mixed>  $input
     *
     * @throws Rejection `invalid_payload`, {@see EndQuestion::NOT_IN_FORCE}
     */
    public function entry(array $input): RuleBookEntry
    {
        return $this->question->entry((string) PayloadFields::id($input, 'rule_version_id', 'invalid_payload'));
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
        return $this->actions->run($actor, new EndRule(Arr::string($command->input, 'rule_version_id')), $command->idempotencyKey);
    }
}
