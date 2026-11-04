<?php

namespace App\Domain\Conversation;

use App\Domain\Conversation\Blocks\BlockType;
use App\Domain\Conversation\Blocks\BlockTypes;
use App\Domain\Conversation\Blocks\FreeTime\FreeTimeBlock;
use App\Domain\Conversation\Blocks\ScheduleDay\ScheduleDayBlock;
use App\Domain\Conversation\Blocks\ScheduleMonth\ScheduleMonthBlock;
use App\Domain\Conversation\Blocks\ScheduleWeek\ScheduleWeekBlock;
use App\Domain\Conversation\Blocks\Visits\VisitsBlock;
use App\Domain\Conversation\Changes\ChangeSentence;
use App\Domain\Conversation\Changes\Sentences\FromData\DataChangeSentence;
use App\Domain\Conversation\Events\EntryAdded;
use App\Domain\Conversation\Kinds\Block\BlockKind;
use App\Domain\Conversation\Kinds\EntryKind;
use App\Domain\Conversation\Kinds\EntryKinds;
use App\Domain\Conversation\Kinds\ProposalRef\ProposalEntries;
use App\Domain\Conversation\Kinds\ProposalRef\ProposalRefKind;
use App\Domain\Conversation\Kinds\StepRef\StepRefKind;
use App\Domain\Conversation\Kinds\TextAssistant\TextAssistantKind;
use App\Domain\Conversation\Kinds\TextUser\TextUserKind;
use App\Domain\Conversation\Stream\ConversationStream;
use App\Domain\Conversation\Stream\EntryRelay;
use App\Domain\Conversation\Stream\Gateway\GatewayStream;
use App\Domain\Conversation\Stream\Off\StreamOff;
use App\Domain\Events\EventsServiceProvider;
use Illuminate\Support\ServiceProvider;

/**
 * Modul rozhovoru: druhy záznamů a druhy bloků jako moduly v registrech, typ události, stream do
 * aplikace řemeslníka a konzumenti, kteří do rozhovoru připisují návrhy a hlásí nové záznamy.
 * Nový druh záznamu nebo bloku = nový modul a registrace tady.
 */
final class ConversationServiceProvider extends ServiceProvider
{
    /** Druhy záznamů rozhovoru ({@see EntryKind}). */
    public const string KINDS = 'conversation.kinds';

    /** Druhy bloků ({@see BlockType}). */
    public const string BLOCK_TYPES = 'conversation.block_types';

    public function register(): void
    {
        $this->app->tag([TextUserKind::class, TextAssistantKind::class, BlockKind::class, ProposalRefKind::class, StepRefKind::class], self::KINDS);
        EntryKinds::bind($this->app, self::KINDS);
        $this->app->tag([ScheduleDayBlock::class, ScheduleWeekBlock::class, ScheduleMonthBlock::class, FreeTimeBlock::class, VisitsBlock::class], self::BLOCK_TYPES);
        BlockTypes::bind($this->app, self::BLOCK_TYPES);
        // Bez adresy gateway stream nikam nevede, aplikace dočte rozhovor po kurzoru (#219).
        $this->app->bind(ConversationStream::class, function (): ConversationStream {
            $url = config('services.gateway.url');
            $secret = config('services.gateway.secret');

            return is_string($url) && $url !== '' ? new GatewayStream($url, is_string($secret) ? $secret : '') : new StreamOff;
        });
        // TODO(#42): větu o změnách složí tah `tradesman` nad seznamem změn (šev 3); režim
        // `tradesman` je od #219, věta z tahu ne. Vstup `ChangeSentence` (`Changes\ChangesSince`)
        // dnes nese jen počty: do něj přibude seznam změn, nebo se vstup rozhraní rozšíří. Jestli
        // věta z kódu zůstane jako záloha a jak se věta z tahu (asynchronní) dostane do dne, je
        // otevřené.
        $this->app->bind(ChangeSentence::class, DataChangeSentence::class);

        $this->app->tag([EntryAdded::class], EventsServiceProvider::TYPES);
        $this->app->tag([ProposalEntries::class, EntryRelay::class], EventsServiceProvider::CONSUMERS);
    }
}
