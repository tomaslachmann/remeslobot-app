<?php

namespace App\Domain\Rooms\Outbound\Settings;

use App\Domain\Actions\Action;
use App\Domain\Actions\ActionContext;
use App\Domain\Actions\Ceiling\ConcernsNoCustomer;
use App\Domain\Actions\Rejection;
use App\Domain\Actions\Risk\AlwaysConfirm\AlwaysConfirm;
use App\Domain\Rules\Actions\AgreeRule;
use App\Domain\Rules\Kinds\InitiationWindow\InitiationWindowKind;
use App\Domain\Rules\RuleOrigin;
use App\Domain\Rules\RulesInEffect;
use App\Domain\Rules\Scopes\Company\CompanyScopeType;
use InvalidArgumentException;

/**
 * Řemeslník nastaví, kdy parťák smí zákazníkům sám psát (tiché hodiny jsou mimo okno). Parťák
 * si okno sám nezmění (rozhodnutí manažera k #36 z ADR 0033): jiného aktéra než řemeslníka
 * akce odmítne. Pevnou zeď 22:00–06:00 nastavení nepřebije, platí vždy. Okno je týden ve tvaru
 * `WorkingHours`. Okno je dohoda firmy `initiation_window` a ta je o něm jediná pravda (#260 část a2,
 * orchestrátor 21. 11. 2026, varianta A): akce ji zapíše cestou dohod ({@see AgreeRule}), změna platnou
 * dohodu nahradí a stejné okno nic nezmění. Zápis drží výhradní zámek nastavení, takže zařazení a
 * převzetí zprávy okno nepřečtou uprostřed změny ({@see OutboundSettingsLock}).
 */
final readonly class SetInitiationWindow implements Action, AlwaysConfirm, ConcernsNoCustomer
{
    /**
     * @param  array<mixed>  $week  ISO den (1 = pondělí) => úseky [['09:00', '18:00'], …]
     */
    public function __construct(public array $week) {}

    /**
     * Platná dohoda o okně (`rule_id`, `rule_version_id`); stejné okno vrátí platnou verzi beze změny.
     *
     * @return array{rule_id: string, rule_version_id: string}
     */
    public function handle(ActionContext $context): array
    {
        OutboundSettingsWrite::tradesmanOnly($context);
        try {
            $params = ['week' => InitiationWindowKind::week($this->week)];
        } catch (InvalidArgumentException $e) {
            throw new Rejection('invalid_initiation_window', $e->getMessage());
        }
        // Platné okno se čte pod zámkem, který si zápis dohody bere tak jako tak (druh okna, `LocksBeforeAgreement`).
        OutboundSettingsLock::exclusive($context);
        $current = app(RulesInEffect::class)->onScope(InitiationWindowKind::NAME, CompanyScopeType::NAME, $context->companyId())[0] ?? null;
        if ($current?->ruleId !== null && $current->versionId !== null && $current->params === $params) {
            return ['rule_id' => $current->ruleId, 'rule_version_id' => $current->versionId];
        }
        // Větu složí druh okna z týdne sám (`ComposesSentence`).
        /** @var array{rule_id: string, rule_version_id: string, version: int} $agreed výsledek `RuleRecords` */
        $agreed = new AgreeRule(InitiationWindowKind::NAME, CompanyScopeType::NAME, null, '', RuleOrigin::Sentence->value, $params, supersedes: $current?->versionId)->handle($context);

        return ['rule_id' => $agreed['rule_id'], 'rule_version_id' => $agreed['rule_version_id']];
    }
}
