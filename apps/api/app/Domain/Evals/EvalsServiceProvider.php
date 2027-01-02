<?php

namespace App\Domain\Evals;

use App\Domain\Ai\ToolResult;
use App\Domain\Evals\Cases\CaseKind;
use App\Domain\Evals\Cases\CaseKinds;
use App\Domain\Evals\Kinds\AccountGender\AccountGenderKind;
use App\Domain\Evals\Kinds\ChangeSentence\ChangeSentenceKind;
use App\Domain\Evals\Kinds\ClaimCheck\ClaimCheckKind;
use App\Domain\Evals\Kinds\Dossier\DossierKind;
use App\Domain\Evals\Kinds\PersonName\PersonNameKind;
use App\Domain\Evals\Kinds\Reply\ReplyKind;
use App\Domain\Evals\Kinds\Turn\Fixtures\Activities\ActivitiesFixture;
use App\Domain\Evals\Kinds\Turn\Fixtures\Agreements\AgreementsFixture;
use App\Domain\Evals\Kinds\Turn\Fixtures\Appointments\AppointmentsFixture;
use App\Domain\Evals\Kinds\Turn\Fixtures\Calendar\CalendarFixture;
use App\Domain\Evals\Kinds\Turn\Fixtures\Changes\ChangesFixture;
use App\Domain\Evals\Kinds\Turn\Fixtures\CompanySubject\CompanySubjectFixture;
use App\Domain\Evals\Kinds\Turn\Fixtures\Costs\CostsFixture;
use App\Domain\Evals\Kinds\Turn\Fixtures\Cue\CueFixture;
use App\Domain\Evals\Kinds\Turn\Fixtures\Decided\DecidedFixture;
use App\Domain\Evals\Kinds\Turn\Fixtures\Fixture;
use App\Domain\Evals\Kinds\Turn\Fixtures\Fixtures;
use App\Domain\Evals\Kinds\Turn\Fixtures\History\HistoryFixture;
use App\Domain\Evals\Kinds\Turn\Fixtures\Holds\HoldsFixture;
use App\Domain\Evals\Kinds\Turn\Fixtures\Invoices\InvoicesFixture;
use App\Domain\Evals\Kinds\Turn\Fixtures\JobReminders\JobRemindersFixture;
use App\Domain\Evals\Kinds\Turn\Fixtures\Jobs\JobsFixture;
use App\Domain\Evals\Kinds\Turn\Fixtures\JobSubject\JobSubjectFixture;
use App\Domain\Evals\Kinds\Turn\Fixtures\Member\MemberFixture;
use App\Domain\Evals\Kinds\Turn\Fixtures\Memories\MemoriesFixture;
use App\Domain\Evals\Kinds\Turn\Fixtures\Messages\MessagesFixture;
use App\Domain\Evals\Kinds\Turn\Fixtures\People\PeopleFixture;
use App\Domain\Evals\Kinds\Turn\Fixtures\Profile\ProfileFixture;
use App\Domain\Evals\Kinds\Turn\Fixtures\Quotes\QuotesFixture;
use App\Domain\Evals\Kinds\Turn\Fixtures\Returned\ReturnedFixture;
use App\Domain\Evals\Kinds\Turn\Fixtures\Seen\SeenFixture;
use App\Domain\Evals\Kinds\Turn\Fixtures\TradesmanMessages\TradesmanMessagesFixture;
use App\Domain\Evals\Kinds\Turn\Fixtures\Waiting\WaitingFixture;
use App\Domain\Evals\Kinds\Turn\Outcome\AiDisclosure\AiDisclosureCheck;
use App\Domain\Evals\Kinds\Turn\Outcome\ChangeSentence\ChangeSentenceCheck;
use App\Domain\Evals\Kinds\Turn\Outcome\Database\DatabaseCheck;
use App\Domain\Evals\Kinds\Turn\Outcome\Judge\JudgeCheck;
use App\Domain\Evals\Kinds\Turn\Outcome\LastMessage\LastMessageCheck;
use App\Domain\Evals\Kinds\Turn\Outcome\OutcomeCheck;
use App\Domain\Evals\Kinds\Turn\Outcome\OutcomeChecks;
use App\Domain\Evals\Kinds\Turn\TurnKind;
use App\Domain\Evals\Running\JudgmentExport\ChangeSentence\ChangeSentenceJudgment;
use App\Domain\Evals\Running\JudgmentExport\ClaimCheck\ClaimCheckJudgment;
use App\Domain\Evals\Running\JudgmentExport\Conversation\ConversationJudgment;
use App\Domain\Evals\Running\JudgmentExport\JudgmentExport;
use App\Domain\Evals\Running\JudgmentExport\JudgmentKinds;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\ServiceProvider;

/**
 * Eval sada (návrh §6.1, #217): příkaz `evals:run` a druhy případů, seedů a kontrol koncového
 * stavu jako moduly v registrech. Nový druh = nový modul v podsložce a řádek tady.
 */
final class EvalsServiceProvider extends ServiceProvider
{
    /** Druhy případů ({@see CaseKind}). */
    public const string KINDS = 'evals.kinds';

    /** Druhy seedu případu `turn` ({@see Fixture}); seedují v tomto pořadí. */
    public const string FIXTURES = 'evals.fixtures';

    /** Kontroly koncového stavu případu `turn` ({@see OutcomeCheck}). */
    public const string OUTCOMES = 'evals.outcomes';

    public const string JUDGMENTS = 'evals.judgments';

    public function register(): void
    {
        $this->app->tag([ReplyKind::class, TurnKind::class, ChangeSentenceKind::class, PersonNameKind::class, AccountGenderKind::class, DossierKind::class, ClaimCheckKind::class], self::KINDS);
        // Pořadí je pořadí seedů: řemeslník, obor a region firmy, kalendář a lidé před zakázkami, pamětí, termíny, podrženími, nabídkami, fakturami a zprávami, historie před novými zprávami,
        // starší čekající návrhy, rozhodnuté karty a vrácené zprávy nad místností ze zpráv, připomínky zakázky až po termínech, Minule až po zprávách, změny po Minule,
        // podnět až nad hotovou složkou.
        $this->app->tag([
            MemberFixture::class, ActivitiesFixture::class, AgreementsFixture::class, ProfileFixture::class, CalendarFixture::class, PeopleFixture::class, JobsFixture::class, CostsFixture::class, MemoriesFixture::class,
            AppointmentsFixture::class, HoldsFixture::class, QuotesFixture::class, InvoicesFixture::class, HistoryFixture::class, MessagesFixture::class, TradesmanMessagesFixture::class, JobSubjectFixture::class, CompanySubjectFixture::class, JobRemindersFixture::class, WaitingFixture::class, DecidedFixture::class, ReturnedFixture::class,
            SeenFixture::class, ChangesFixture::class, CueFixture::class,
        ], self::FIXTURES);
        $this->app->tag([LastMessageCheck::class, AiDisclosureCheck::class, DatabaseCheck::class, JudgeCheck::class, ChangeSentenceCheck::class], self::OUTCOMES);

        $this->app->tag([ConversationJudgment::class, ChangeSentenceJudgment::class, ClaimCheckJudgment::class], self::JUDGMENTS);
        JudgmentKinds::bind($this->app, self::JUDGMENTS);
        $this->app->singleton(JudgmentExport::class);

        CaseKinds::bind($this->app, self::KINDS);
        Fixtures::bind($this->app, self::FIXTURES);
        OutcomeChecks::bind($this->app, self::OUTCOMES);
    }

    public function boot(): void
    {
        if ($this->app->runningInConsole()) {
            $this->commands([RunEvalsCommand::class, ConcludeEvalsCommand::class]);
            Event::listen(ToolResult::class, $this->app->make(JudgmentExport::class)->recordToolResult(...));
        }
    }
}
