<?php

namespace App\Domain\Conversation;

use App\Domain\Conversation\Blocks\AssistantPairs\AssistantPairsBlock;
use App\Domain\Conversation\Blocks\BlockType;
use App\Domain\Conversation\Blocks\BlockTypes;
use App\Domain\Conversation\Blocks\FreeTime\FreeTimeBlock;
use App\Domain\Conversation\Blocks\HandoverProtocol\HandoverProtocolBlock;
use App\Domain\Conversation\Blocks\LearnedWeek\LearnedWeekBlock;
use App\Domain\Conversation\Blocks\Paper\PaperBlock;
use App\Domain\Conversation\Blocks\PaperCard;
use App\Domain\Conversation\Blocks\ScheduleDay\ScheduleDayBlock;
use App\Domain\Conversation\Blocks\ScheduleMonth\ScheduleMonthBlock;
use App\Domain\Conversation\Blocks\ScheduleWeek\ScheduleWeekBlock;
use App\Domain\Conversation\Blocks\Visits\VisitsBlock;
use App\Domain\Conversation\Events\EntryAdded;
use App\Domain\Conversation\Kinds\AppAction\AppActionEntries;
use App\Domain\Conversation\Kinds\AppAction\AppActionKind;
use App\Domain\Conversation\Kinds\Block\BlockKind;
use App\Domain\Conversation\Kinds\EntryKind;
use App\Domain\Conversation\Kinds\EntryKinds;
use App\Domain\Conversation\Kinds\Erased\ErasedKind;
use App\Domain\Conversation\Kinds\FileUser\ConversationFileRetention;
use App\Domain\Conversation\Kinds\FileUser\FileUserKind;
use App\Domain\Conversation\Kinds\LearnedWeek\LearnedWeekKind;
use App\Domain\Conversation\Kinds\ProposalOutcome\ProposalOutcomeKind;
use App\Domain\Conversation\Kinds\ProposalRef\ProposalEntries;
use App\Domain\Conversation\Kinds\ProposalRef\ProposalRefKind;
use App\Domain\Conversation\Kinds\StepRef\StepRefKind;
use App\Domain\Conversation\Kinds\TextAssistant\TextAssistantKind;
use App\Domain\Conversation\Kinds\TextUser\TextUserKind;
use App\Domain\Conversation\Stream\ConversationStream;
use App\Domain\Conversation\Stream\EntryRelay;
use App\Domain\Conversation\Stream\Gateway\GatewayConfig;
use App\Domain\Conversation\Stream\ProposalRelay;
use App\Domain\Events\EventsServiceProvider;
use App\Domain\Files\FilesServiceProvider;
use Illuminate\Support\ServiceProvider;

/**
 * Modul rozhovoru: druhy záznamů a druhy bloků jako moduly v registrech, typ události, stream do
 * aplikace řemeslníka a konzumenti, kteří do rozhovoru připisují návrhy a úkony řemeslníka v aplikaci a hlásí nové záznamy.
 * Nový druh záznamu nebo bloku = nový modul a registrace tady. Větu o změnách
 * ({@see Changes\ChangeSentence}) skládá tah `tradesman` (#461), proto ji váže modul parťáka.
 */
final class ConversationServiceProvider extends ServiceProvider
{
    /** Druhy záznamů rozhovoru ({@see EntryKind}). */
    public const string KINDS = 'conversation.kinds';

    /** Druhy bloků ({@see BlockType}). */
    public const string BLOCK_TYPES = 'conversation.block_types';

    public function register(): void
    {
        $this->app->tag([TextUserKind::class, FileUserKind::class, TextAssistantKind::class, BlockKind::class, ProposalRefKind::class, ProposalOutcomeKind::class, StepRefKind::class, LearnedWeekKind::class, AppActionKind::class, ErasedKind::class], self::KINDS);
        EntryKinds::bind($this->app, self::KINDS);
        $this->app->tag([ConversationFileRetention::class], FilesServiceProvider::RETENTION_CLASSES);
        $this->app->tag([ScheduleDayBlock::class, ScheduleWeekBlock::class, ScheduleMonthBlock::class, FreeTimeBlock::class, VisitsBlock::class, LearnedWeekBlock::class, AssistantPairsBlock::class, HandoverProtocolBlock::class, PaperBlock::class], self::BLOCK_TYPES);
        BlockTypes::bind($this->app, self::BLOCK_TYPES);
        $this->app->bind(PaperCard::class, PaperBlock::class);
        $this->app->bind(ConversationStream::class, fn (): ConversationStream => GatewayConfig::stream());

        $this->app->tag([EntryAdded::class], EventsServiceProvider::TYPES);
        $this->app->tag([ProposalEntries::class, AppActionEntries::class, EntryRelay::class, ProposalRelay::class], EventsServiceProvider::CONSUMERS);
    }

    /** Chybná konfigurace gateway (adresa bez tajemství) shodí start, ne až první tah. */
    public function boot(): void
    {
        GatewayConfig::stream();
    }
}
