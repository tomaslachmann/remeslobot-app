<?php

namespace App\Domain\Evals;

use App\Domain\Ai\ToolResult;
use App\Domain\Evals\Cases\CaseKind;
use App\Domain\Evals\Cases\CaseKinds;
use App\Domain\Evals\Cases\LabelledSet;
use App\Domain\Evals\Kinds\ChangeSentence\ChangeSentenceKind;
use App\Domain\Evals\Kinds\LabelledJudge\Judges\ChangeSentence\SentenceOldJudge;
use App\Domain\Evals\Kinds\LabelledJudge\Judges\Conversation\ConversationOldJudge;
use App\Domain\Evals\Kinds\LabelledJudge\Judges\OldJudge;
use App\Domain\Evals\Kinds\LabelledJudge\Judges\OldJudges;
use App\Domain\Evals\Kinds\LabelledJudge\LabelledSetCases;
use App\Domain\Evals\Kinds\PersonName\PersonNameKind;
use App\Domain\Evals\Kinds\Reply\ReplyKind;
use App\Domain\Evals\Kinds\Turn\Fixtures\Appointments\AppointmentsFixture;
use App\Domain\Evals\Kinds\Turn\Fixtures\Calendar\CalendarFixture;
use App\Domain\Evals\Kinds\Turn\Fixtures\Changes\ChangesFixture;
use App\Domain\Evals\Kinds\Turn\Fixtures\Fixture;
use App\Domain\Evals\Kinds\Turn\Fixtures\Fixtures;
use App\Domain\Evals\Kinds\Turn\Fixtures\Jobs\JobsFixture;
use App\Domain\Evals\Kinds\Turn\Fixtures\Member\MemberFixture;
use App\Domain\Evals\Kinds\Turn\Fixtures\Messages\MessagesFixture;
use App\Domain\Evals\Kinds\Turn\Fixtures\People\PeopleFixture;
use App\Domain\Evals\Kinds\Turn\Fixtures\Seen\SeenFixture;
use App\Domain\Evals\Kinds\Turn\Fixtures\TradesmanMessages\TradesmanMessagesFixture;
use App\Domain\Evals\Kinds\Turn\Fixtures\Waiting\WaitingFixture;
use App\Domain\Evals\Kinds\Turn\Outcome\ChangeSentence\ChangeSentenceCheck;
use App\Domain\Evals\Kinds\Turn\Outcome\Database\DatabaseCheck;
use App\Domain\Evals\Kinds\Turn\Outcome\Judge\JudgeCheck;
use App\Domain\Evals\Kinds\Turn\Outcome\LastMessage\LastMessageCheck;
use App\Domain\Evals\Kinds\Turn\Outcome\OutcomeCheck;
use App\Domain\Evals\Kinds\Turn\Outcome\OutcomeChecks;
use App\Domain\Evals\Kinds\Turn\TurnKind;
use App\Domain\Evals\Running\JudgmentExport\ChangeSentence\ChangeSentenceJudgment;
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

    /** Staří soudci položek označené sady ({@see OldJudge}). */
    public const string OLD_JUDGES = 'evals.old_judges';

    public function register(): void
    {
        $this->app->tag([ReplyKind::class, TurnKind::class, ChangeSentenceKind::class, PersonNameKind::class], self::KINDS);
        // Pořadí je pořadí seedů: řemeslník, kalendář a lidé před zakázkami, termíny a zprávami,
        // starší čekající návrhy, Minule až po zprávách, změny po Minule.
        $this->app->tag([
            MemberFixture::class, CalendarFixture::class, PeopleFixture::class, JobsFixture::class,
            AppointmentsFixture::class, MessagesFixture::class, TradesmanMessagesFixture::class, WaitingFixture::class, SeenFixture::class, ChangesFixture::class,
        ], self::FIXTURES);
        $this->app->tag([LastMessageCheck::class, DatabaseCheck::class, JudgeCheck::class, ChangeSentenceCheck::class], self::OUTCOMES);

        // TODO(#569): staří soudci nad označenou sadou (běh B, #568) se po přepnutí na promptfoo smažou.
        $this->app->tag([ConversationOldJudge::class, SentenceOldJudge::class], self::OLD_JUDGES);
        OldJudges::bind($this->app, self::OLD_JUDGES);
        $this->app->bind(LabelledSet::class, LabelledSetCases::class);

        $this->app->tag([ConversationJudgment::class, ChangeSentenceJudgment::class], self::JUDGMENTS);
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
