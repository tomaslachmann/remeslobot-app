<?php

namespace App\Domain\Assistant\PersonErasure;

use App\Domain\Actions\ActionContext;
use App\Domain\Actions\ForgettableInput;
use App\Domain\Actions\InvocationInput;
use App\Domain\Company\Membership;
use App\Domain\Conversation\Actions\KeepChangeSentence;
use App\Domain\Conversation\Actions\KeepConversationSummary;
use App\Domain\Conversation\Changes\Prepared\LockedSentence;
use App\Domain\Conversation\Changes\Prepared\PreparedSentence;
use App\Domain\Conversation\Summaries\ConversationSummary;
use App\Domain\Drawer\Searches\Actions\AdvanceDrawerSearch;
use App\Domain\Drawer\Searches\Actions\StartDrawerSearch;
use App\Domain\Drawer\Searches\DrawerSearch;
use App\Domain\People\Erasure\ErasureStep;
use App\Domain\People\Erasure\LocksBeforeErasure;
use App\Domain\People\Person;
use App\Support\Tenancy\UserContext;
use Closure;

/**
 * Krok výmazu člověka pro texty, které parťák složil z rozhovorů (#298, díl 2; ADR 0040): shrnutí rozhovoru
 * (`conversation_summaries`), připravená věta o změnách (`conversation_change_sentences`) a hledání v šuplíku
 * (`drawer_searches`: otázka, průběh, odpověď). Jmenují lidi, vazbu na člověka nemají a text se nečte (ADR 0041), proto
 * se mažou plošně za celou firmu, stejně jako paměť nástrojů. Shrnutí i věta se složí znovu z toho, co v rozhovoru
 * zůstalo; hledání bylo jednorázové. Tentýž text nesou vstupy příkazů, které ho zapsaly, a vyprázdní se s ním (#1570).
 *
 * Řádky patří jen svému uživateli (RLS `company_user_owner`), proto krok maže postupně v kontextu každého člena firmy.
 * Maže se v transakci výmazu, takže odmítnutý výmaz nic nesmaže. Shrnutí, které se právě skládá, se po výmazu neuloží
 * ({@see ConversationSummary::lock()}, `summary_before_erasure`), stejně jako věta o změnách
 * ({@see LockedSentence::lock()}, `sentence_before_erasure`). Hledání, které právě běží, zmizí taky: jeho tah skončí bez zápisu a řemeslník se
 * zeptá znovu.
 */
final readonly class DerivedTextErasureStep implements ErasureStep, LocksBeforeErasure
{
    /** @var list<class-string<ForgettableInput>> příkazy, které tyhle texty zapisují */
    private const array WRITERS = [KeepConversationSummary::class, KeepChangeSentence::class, StartDrawerSearch::class, AdvanceDrawerSearch::class];

    public function name(): string
    {
        return 'assistant_derived_texts';
    }

    public function lock(ActionContext $context, array $personIds): void
    {
        self::asEachMember(function (string $userId) use ($context): void {
            ConversationSummary::lock($context->companyId(), $userId);
            LockedSentence::lock($context->companyId(), $userId);
            DrawerSearch::query()->orderBy('id')->lockForUpdate()->pluck('id');
        });
    }

    public function erase(ActionContext $context, Person $person, array $personIds): void
    {
        self::asEachMember(function (): void {
            ConversationSummary::query()->delete();
            PreparedSentence::query()->delete();
            DrawerSearch::query()->delete();
        });
        foreach (self::WRITERS as $type) {
            InvocationInput::clearAll($context, $type);
        }
    }

    /** @param  Closure(string): void  $work */
    private static function asEachMember(Closure $work): void
    {
        /** @var list<string> $userIds */
        $userIds = Membership::query()->orderBy('user_id')->pluck('user_id')->all();

        foreach ($userIds as $userId) {
            UserContext::run($userId, fn () => $work($userId));
        }
    }
}
