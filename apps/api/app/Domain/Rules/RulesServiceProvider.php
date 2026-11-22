<?php

namespace App\Domain\Rules;

use App\Domain\Events\EventsServiceProvider;
use App\Domain\People\PeopleServiceProvider;
use App\Domain\Rules\Events\RuleAgreed;
use App\Domain\Rules\Kinds\BriefingTime\BriefingTimeKind;
use App\Domain\Rules\Kinds\Free\FreeKind;
use App\Domain\Rules\Kinds\InitiationWindow\InitiationWindowKind;
use App\Domain\Rules\Kinds\NeverInitiate\NeverInitiateKind;
use App\Domain\Rules\Kinds\RuleKind;
use App\Domain\Rules\Kinds\RuleKinds;
use App\Domain\Rules\Kinds\Tone\ToneKind;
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
 * Modul dohod (CONTEXT: Dohoda, v kódu pravidlo): druhy, typy rozsahu a typy událostí.
 *
 * TODO(#260): druh `autonomy` (část c, po #58); vynucený, `EXCLUDE` je na něj připravený.
 */
final class RulesServiceProvider extends ServiceProvider
{
    /** Druhy dohod ({@see RuleKind}) se registrují pod tímto tagem. */
    public const string KINDS = 'rules.kinds';

    /** Typy rozsahu ({@see ScopeType}) se registrují pod tímto tagem. */
    public const string SCOPES = 'rules.scopes';

    public function register(): void
    {
        $this->app->tag([NeverInitiateKind::class, BriefingTimeKind::class, InitiationWindowKind::class, ToneKind::class, FreeKind::class], self::KINDS);
        $this->app->tag([CompanyScopeType::class, RoleScopeType::class, GroupScopeType::class, PersonScopeType::class, JobScopeType::class], self::SCOPES);

        RuleKinds::bind($this->app, self::KINDS);
        ScopeTypes::bind($this->app, self::SCOPES);

        $this->app->tag([RuleAgreed::class], EventsServiceProvider::TYPES);
        $this->app->tag([PersonScopeMergeStep::class], PeopleServiceProvider::MERGE_STEPS);
    }
}
