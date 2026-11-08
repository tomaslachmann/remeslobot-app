<?php

namespace App\Http\Controllers\Storefront;

use App\Domain\Assistant\AssistantMode;
use App\Domain\Assistant\AssistantTurns;
use App\Domain\Assistant\Subjects\Room\RoomTurnSubject;
use App\Domain\Company\Profile\PublicStorefront;
use App\Domain\Rooms\Channels\Storefront\StorefrontReplies;
use App\Http\RateLimits;
use Illuminate\Http\Request;

final readonly class StorefrontLiveController
{
    /**
     * Jak dlouho od posledního života tahu smí svítit „píše…“. Mezi dvěma záznamy tahu je nejvýš
     * jedno volání modelu (timeout 60 s) a nástroj; po pádu workeru psaní do této doby zhasne.
     */
    private const int TYPING_MAX_AGE_SECONDS = 120;

    /**
     * Stav výlohy pro gateway. Přístup určuje podepsaná cookie výlohy.
     *
     * @return array{typing: bool, messages: list<array{id: string, text: string, cursor: string}>}
     */
    public function __invoke(Request $request, string $slug, StorefrontReplies $replies, AssistantTurns $turns): array
    {
        $companyId = PublicStorefront::companyId($slug) ?? abort(404);
        abort_unless($request->session()->get(RateLimits::STOREFRONT_LIVE_SESSION.'.'.$companyId) === true, 404);
        $request->validate(['after' => ['sometimes', 'string', 'regex:/\A[0-9]{1,18}:[0-9]{1,18}\z/']]);
        $after = $request->string('after', '0:0')->value();
        $snapshot = $replies->since($companyId, $request->session()->getId(), $after);
        $roomId = $snapshot['room_id'];

        return [
            // Píše jen tah, který odpovídá zákazníkovi; Hlídač nad místností jen přemýšlí.
            'typing' => $roomId !== null && $turns->isReplying($companyId, AssistantMode::Customer, RoomTurnSubject::NAME, $roomId, self::TYPING_MAX_AGE_SECONDS),
            'messages' => $snapshot['messages'],
        ];
    }
}
