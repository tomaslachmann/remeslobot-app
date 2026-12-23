<?php

namespace App\Domain\Assistant\PersonErasure;

use App\Domain\Actions\ActionContext;
use App\Domain\Company\Membership;
use App\Domain\Conversation\Summaries\ConversationSummary;
use App\Domain\Drawer\Searches\DrawerSearch;
use App\Domain\People\Erasure\ErasureStep;
use App\Domain\People\Person;
use App\Support\Tenancy\UserContext;

/**
 * Krok výmazu člověka pro texty, které parťák složil z rozhovorů (#298, díl 2; ADR 0040): shrnutí rozhovoru
 * (`conversation_summaries`) a hledání v šuplíku (`drawer_searches`: otázka, průběh, odpověď). Jmenují lidi, vazbu na
 * člověka nemají a text se nečte (ADR 0041), proto se mažou plošně za celou firmu, stejně jako paměť nástrojů. Shrnutí
 * se při dalším záznamu složí znovu z toho, co v rozhovoru zůstalo; hledání bylo jednorázové.
 *
 * Řádky patří jen svému uživateli (RLS `company_user_owner`), proto krok maže postupně v kontextu každého člena firmy.
 * Maže se v transakci výmazu, takže odmítnutý výmaz nic nesmaže. Hledání, které právě běží, zmizí taky: jeho tah
 * skončí bez zápisu a řemeslník se zeptá znovu.
 */
final readonly class DerivedTextErasureStep implements ErasureStep
{
    public function name(): string
    {
        return 'assistant_derived_texts';
    }

    public function erase(ActionContext $context, Person $person, array $personIds): void
    {
        /** @var list<string> $userIds */
        $userIds = Membership::query()->orderBy('user_id')->pluck('user_id')->all();

        foreach ($userIds as $userId) {
            UserContext::run($userId, function (): void {
                ConversationSummary::query()->delete();
                DrawerSearch::query()->orderBy('id')->lockForUpdate()->pluck('id');
                DrawerSearch::query()->delete();
            });
        }
    }
}
