<?php

namespace App\Http\Controllers\Storefront;

use App\Domain\Assistant\AssistantTurns;
use App\Domain\Assistant\Subjects\Room\RoomTurnSubject;
use App\Domain\Company\Profile\PublicStorefront;
use App\Domain\Rooms\Channels\Storefront\StorefrontReplies;
use Illuminate\Http\Request;

final readonly class StorefrontLiveController
{
    /**
     * Stav výlohy pro gateway. Přístup určuje podepsaná cookie výlohy.
     *
     * @return array{typing: bool, messages: list<array{id: string, text: string, cursor: string}>}
     */
    public function __invoke(Request $request, string $slug, StorefrontReplies $replies, AssistantTurns $turns): array
    {
        abort_unless($request->session()->get('storefront_live') === true, 404);
        $companyId = PublicStorefront::companyId($slug) ?? abort(404);
        $request->validate(['after' => ['sometimes', 'string', 'regex:/\A[0-9]{1,18}:[0-9]{1,18}\z/']]);
        $after = $request->string('after', '0:0')->value();
        $snapshot = $replies->since($companyId, $request->session()->getId(), $after);
        $roomId = $snapshot['room_id'];

        return [
            'typing' => $roomId !== null && $turns->isRunning($companyId, RoomTurnSubject::NAME, $roomId),
            'messages' => $snapshot['messages'],
        ];
    }
}
