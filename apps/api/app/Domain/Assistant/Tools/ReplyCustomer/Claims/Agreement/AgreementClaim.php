<?php

namespace App\Domain\Assistant\Tools\ReplyCustomer\Claims\Agreement;

use App\Domain\Actions\Risk\Free\Free;
use App\Domain\Ai\Schemas\StrictSchema;
use App\Domain\Assistant\ClaimChecks\Kinds\CustomerReply\CustomerReplyCheck;
use App\Domain\Assistant\Context\CustomerAgreements\CustomerAgreements;
use App\Domain\Assistant\Script\ScriptContent;
use App\Domain\Assistant\Tools\ReplyCustomer\Claims\SingleIdClaim;
use App\Domain\Rules\RuleInEffect;
use Carbon\CarbonImmutable;

/**
 * Tvrzení `agreement` (#1220, návrh fáze v #1207 „U7“): odpověď se opírá o volnou dohodu řemeslníka, která pro
 * zákazníka tahu platí („Malování nedělám“). Model vybírá jen ID verze z kontextu tahu ({@see CustomerAgreements}),
 * větu a rozsah dá kód z dohod, které pro zákazníka scénáře platí teď: dohoda jiného zákazníka, jiné firmy, ukončená
 * nebo vymyšlená oporu nedá. Je to opora pro kontrolu, ne věta z kódu: Bára to řekne vlastními slovy, proto nemá frázi.
 *
 * Cenu a lhůtu tvrzení podepře, ale jen tu, kterou věta dohody sama obsahuje (zakladatel 21. 11. 2026, #1220: „Ano,
 * z dohody smí“; co si řemeslník sám napsal do dohody pro všechny, smí Bára říct beze schválení). Slevu, konkrétní
 * termín, dostupnost ani slib nad rámec věty nepodepře (termín je z kalendáře, sleva vždy na potvrzení, slib bez
 * opory neodejde nikdy: zakladatel 7. 11. 2026). Drží to kontrola odpovědi ({@see CustomerReplyCheck}), kód text
 * dohody nečte (ADR 0041). Proto odpověď s ním odejde sama jako `info`; dohodu potvrdil řemeslník a zákazník ji
 * nezmění (`AgreeRule`).
 *
 * Model ho posílá ve společné větvi `{kind, id}` ({@see SingleIdClaim}): vlastní větev by rozpočet strict schémat
 * režimu customer přetáhla, až přibylo tvrzení `quote_acceptance_link` (#1965).
 */
final readonly class AgreementClaim implements Free, SingleIdClaim
{
    public const string NAME = 'agreement';

    public function __construct(private CustomerAgreements $agreements) {}

    public function name(): string
    {
        return self::NAME;
    }

    public function idKey(): string
    {
        return 'agreement_id';
    }

    /** TODO(#746): změna textu pro model bez evalu. */
    public function schema(): array
    {
        return StrictSchema::object([
            'kind' => ['type' => 'string', 'enum' => [self::NAME]],
            $this->idKey() => [
                'type' => 'string',
                'description' => 'id dohody s řemeslníkem z kontextu (řádek „- id …“), o kterou se odpověď opírá. Co z ní pro zákazníka plyne, řekni vlastními slovy. Cenu a lhůtu dokládá jen tu, kterou věta dohody sama obsahuje. Slevu, konkrétní termín, dostupnost ani slib nad rámec věty dohody nedokládá.',
            ],
        ]);
    }

    public function support(array $claim, ScriptContent $script): ?array
    {
        $id = $claim['agreement_id'] ?? null;
        $rule = is_string($id)
            ? array_find($this->agreements->inEffect($script->personId, CarbonImmutable::now()), fn (RuleInEffect $agreement) => $agreement->versionId === strtolower($id))
            : null;

        return $rule === null ? null : ['sentence' => $rule->sentence, 'scope' => $rule->scopeType];
    }

    public function riskType(): string
    {
        return self::class;
    }

    /** Dohoda, která pro zákazníka neplatí, je omyl modelu: dostane chybu a odpoví bez ní dalším pokusem. */
    public function endsTurnWithoutSupport(): bool
    {
        return false;
    }

    public function phrase(array $claim, ScriptContent $script): ?string
    {
        return null;
    }
}
