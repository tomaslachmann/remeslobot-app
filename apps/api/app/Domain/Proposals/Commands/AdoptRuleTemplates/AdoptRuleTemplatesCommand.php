<?php

namespace App\Domain\Proposals\Commands\AdoptRuleTemplates;

use App\Domain\Actions\Actions;
use App\Domain\Actions\Actor;
use App\Domain\Actions\PayloadFields;
use App\Domain\Actions\Rejection;
use App\Domain\Actions\Result;
use App\Domain\Proposals\Commands\ApprovedCommand;
use App\Domain\Proposals\Commands\ComposesText;
use App\Domain\Proposals\Commands\LabelsKind;
use App\Domain\Proposals\Subjects\SubjectRef;
use App\Domain\Rules\Actions\AdoptRuleTemplates;
use App\Domain\Rules\Templates\RuleTemplate;
use App\Domain\Rules\Templates\RuleTemplates;

/**
 * Karta „Mám se řídit výchozími dohodami oboru?“ při seznámení (#305): řemeslník jedním „ano“ potvrdí celou šablonu
 * oboru (zakladatel 21. 11. 2026, #262) a zapíše ji {@see AdoptRuleTemplates} za řemeslníka, který souhlasil.
 * Návrh zakládá nástroj `propose_rule_templates`; obor (klíč šablony) vybrala Bára z oboru firmy, kód ho nečte.
 * Karta vyjmenuje kanonické věty šablon, ze kterých firma dohodu ještě nemá ({@see RuleTemplates::notAdopted()}),
 * tedy přesně ty, které potvrzení zapíše. Obor bez šablony nebo šablona, kterou firma už celou má, návrh nezaloží.
 * Podpis zařízení příkaz nechce (zakladatel 25. 11. 2026: žádná operace seznámení nechce podpis).
 */
final readonly class AdoptRuleTemplatesCommand implements ComposesText, LabelsKind
{
    public const string NAME = 'adopt_rule_templates';

    /** TODO(#746): změna textu pro řemeslníka; věty šablon se připojí v uvozovkách. */
    private const string CARD = 'Mám se řídit výchozími dohodami oboru?';

    public function __construct(private Actions $actions, private RuleTemplates $templates) {}

    /** @return array{trade: string} */
    public static function input(string $trade): array
    {
        return ['trade' => $trade];
    }

    public function name(): string
    {
        return self::NAME;
    }

    public function kindLabel(): string
    {
        return 'výchozí dohody oboru';
    }

    /** „Mám se řídit výchozími dohodami oboru? „Nabídky urguj po 3 dnech.“ „Faktury připomínej …““ */
    public function text(array $input): ?string
    {
        try {
            $templates = $this->toAdopt($input);
        } catch (Rejection) {
            return null;
        }

        return self::CARD.' '.implode(' ', array_map(fn (RuleTemplate $template) => '„'.$template->sentence.'“', $templates));
    }

    public function validate(array $input, SubjectRef $subject): void
    {
        $this->toAdopt($input);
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
        $trade = is_string($command->input['trade'] ?? null) ? $command->input['trade'] : '';

        return $this->actions->run($actor, new AdoptRuleTemplates($trade), $command->idempotencyKey);
    }

    /**
     * Šablony oboru ze vstupu, které potvrzení zapíše, ve firmě z kontextu.
     *
     * @param  array<string, mixed>  $input
     * @return non-empty-list<RuleTemplate>
     *
     * @throws Rejection `invalid_payload`, `rule_template_not_found`, `rule_templates_adopted`
     */
    private function toAdopt(array $input): array
    {
        PayloadFields::only($input, ['trade'], [], 'invalid_payload');
        $trade = PayloadFields::text($input, 'trade', 'invalid_payload');
        if ($this->templates->ofTrade($trade) === []) {
            throw new Rejection('rule_template_not_found', 'Pro tenhle obor výchozí dohody nemám.');
        }
        $templates = $this->templates->notAdopted($trade);
        if ($templates === []) {
            throw new Rejection('rule_templates_adopted', 'Výchozí dohody tohohle oboru už firma má, i ty, které řemeslník mezitím ukončil nebo upravil.');
        }

        return $templates;
    }
}
