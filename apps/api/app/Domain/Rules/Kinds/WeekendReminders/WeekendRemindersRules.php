<?php

namespace App\Domain\Rules\Kinds\WeekendReminders;

use App\Domain\Actions\ActionContext;
use App\Domain\Rules\Kinds\CompanyAgreement;
use App\Domain\Rules\RuleInEffect;
use App\Domain\Rules\RuleOrigin;
use App\Domain\Rules\RulesInEffect;
use App\Domain\Rules\RuleTargets;
use App\Domain\Rules\RuleVersion;
use App\Domain\Rules\WeekendReminderAgreement;

/** Odpověď o připomínkách o zakázaném víkendu podle dohody {@see WeekendRemindersKind}. */
final readonly class WeekendRemindersRules implements WeekendReminderAgreement
{
    public function __construct(private RulesInEffect $rules, private CompanyAgreement $agreement, private RuleTargets $targets) {}

    /** Uložená dohoda bez odpovědi je poškozená a čtení selže ({@see RuleInEffect::invalidParams()}). */
    public function allowed(): ?bool
    {
        $rule = $this->rules->of(WeekendRemindersKind::NAME, $this->targets->company());
        if ($rule === null) {
            return null;
        }
        $allowed = $rule->params[WeekendRemindersKind::ALLOWED] ?? null;

        return is_bool($allowed) ? $allowed : throw $rule->invalidParams('chybí ano/ne');
    }

    public function lastVersion(): ?string
    {
        return RuleVersion::query()->where('kind', WeekendRemindersKind::NAME)->orderByDesc('id')->first(['id'])?->id;
    }

    /** Původ je návrh parťáka: ptala se Bára, řemeslník odpověděl. */
    public function answer(ActionContext $context, bool $allowed): array
    {
        return $this->agreement->agree($context, WeekendRemindersKind::NAME, [WeekendRemindersKind::ALLOWED => $allowed], RuleOrigin::Proposal);
    }
}
