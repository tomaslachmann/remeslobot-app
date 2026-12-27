<?php

namespace App\Domain\Rules;

use App\Domain\Actions\Risk\AreaPermissions;
use App\Domain\Events\EventsServiceProvider;
use App\Domain\People\PeopleServiceProvider;
use App\Domain\Proposals\Commands\AdoptRuleTemplates\AdoptRuleTemplatesCommand;
use App\Domain\Proposals\ProposalsServiceProvider;
use App\Domain\Rules\Events\RuleAgreed;
use App\Domain\Rules\Events\RuleEnded;
use App\Domain\Rules\Kinds\Autonomy\AutonomyKind;
use App\Domain\Rules\Kinds\Autonomy\AutonomyRules;
use App\Domain\Rules\Kinds\BriefingTime\BriefingTimeKind;
use App\Domain\Rules\Kinds\CustomerReplies\CustomerRepliesKind;
use App\Domain\Rules\Kinds\CustomerReplies\CustomerRepliesRules;
use App\Domain\Rules\Kinds\Free\FreeKind;
use App\Domain\Rules\Kinds\InitiationWindow\InitiationWindowKind;
use App\Domain\Rules\Kinds\NeverInitiate\NeverInitiateKind;
use App\Domain\Rules\Kinds\RuleKind;
use App\Domain\Rules\Kinds\RuleKinds;
use App\Domain\Rules\Kinds\Tone\ToneKind;
use App\Domain\Rules\Kinds\WeekendReminders\WeekendRemindersKind;
use App\Domain\Rules\Kinds\WeekendReminders\WeekendRemindersRules;
use App\Domain\Rules\PersonErasure\RulesErasureStep;
use App\Domain\Rules\Scopes\Company\CompanyScopeType;
use App\Domain\Rules\Scopes\Group\GroupScopeType;
use App\Domain\Rules\Scopes\Job\JobScopeType;
use App\Domain\Rules\Scopes\Person\Merge\PersonScopeMergeStep;
use App\Domain\Rules\Scopes\Person\PersonScopeType;
use App\Domain\Rules\Scopes\Role\RoleScopeType;
use App\Domain\Rules\Scopes\ScopeType;
use App\Domain\Rules\Scopes\ScopeTypes;
use Illuminate\Support\ServiceProvider;

/**
 * Modul dohod (CONTEXT: Dohoda, v kódu pravidlo): druhy, typy rozsahu, typy událostí a karta šablon oboru. Dohody jsou zároveň
 * oprávnění: povolení oblastí pro bránu (`AreaPermissions`) čte z dohod o samostatnosti (#1446).
 */
final class RulesServiceProvider extends ServiceProvider
{
    /** Druhy dohod ({@see RuleKind}) se registrují pod tímto tagem. */
    public const string KINDS = 'rules.kinds';

    /** Typy rozsahu ({@see ScopeType}) se registrují pod tímto tagem. */
    public const string SCOPES = 'rules.scopes';

    public function register(): void
    {
        $this->app->tag([NeverInitiateKind::class, AutonomyKind::class, BriefingTimeKind::class, CustomerRepliesKind::class, InitiationWindowKind::class, WeekendRemindersKind::class, ToneKind::class, FreeKind::class], self::KINDS);
        $this->app->tag([CompanyScopeType::class, RoleScopeType::class, GroupScopeType::class, PersonScopeType::class, JobScopeType::class], self::SCOPES);

        RuleKinds::bind($this->app, self::KINDS);
        $this->app->bind(AreaPermissions::class, AutonomyRules::class);
        $this->app->bind(AreaGrants::class, AutonomyRules::class);
        $this->app->bind(ReplyAgreements::class, CustomerRepliesRules::class);
        $this->app->bind(WeekendReminderAgreement::class, WeekendRemindersRules::class);
        ScopeTypes::bind($this->app, self::SCOPES);

        $this->app->tag([RuleAgreed::class, RuleEnded::class], EventsServiceProvider::TYPES);
        $this->app->tag([PersonScopeMergeStep::class], PeopleServiceProvider::MERGE_STEPS);
        $this->app->tag([RulesErasureStep::class], PeopleServiceProvider::ERASURE_STEPS);
        // Karta výchozích dohod oboru při seznámení (#305).
        $this->app->tag([AdoptRuleTemplatesCommand::class], ProposalsServiceProvider::COMMANDS);
    }
}
