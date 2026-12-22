<?php

use App\Domain\Company\Company;
use App\Domain\Rooms\Actions\AssignRoom;
use App\Domain\Rooms\IncomingMessage;
use App\Domain\Rooms\Outbound\Actions\ClaimMessage;
use App\Domain\Rooms\Outbound\OutboundStatus;
use Illuminate\Support\Str;
use Tests\Support\Actions\InsertRow;
use Tests\Support\BusinessRegister\CompanyDetailsApi;
use Tests\Support\Companies;
use Tests\Support\CompanyActions;
use Tests\Support\People;
use Tests\Support\Rooms;

/*
 * Šev 1 (#479): vrácení přiřazení člověku, který se po přiřazení sloučil s jiným (#1112). Zprávy leží v místnosti
 * výsledného, odpovědi z místnosti sloučeného v ní mají původ.
 *
 * | Zpráva | Co s ní vrácení udělá |
 * |---|---|
 * | odpověď odeslaná z místnosti sloučeného | je v přehledu a zůstane u výsledného |
 * | zpráva z vracené místnosti odeslaná z místnosti sloučeného | je v přehledu a zůstane u výsledného |
 * | čekající odpověď Báry z místnosti sloučeného | zastaví se a neodejde |
 * | čekající odpověď Báry z vracené místnosti | vrátí se a čeká dál |
 * | zpráva z vracené místnosti, kterou řemeslník vzal zpět | vrátí se, ale nepočítá se (v historii není) |
 * | odpověď na vlastní zprávu sloučeného | nic, v přehledu není |
 */

/** Odchozí zpráva v místnosti `$room` jako odpověď na `$replyTo`. */
function mergedReturnOutbound(Company $company, string $room, string $replyTo, string $status, ?string $dispatchedFrom = null): string
{
    $id = (string) Str::uuid7();
    People::run($company, new InsertRow('room_messages', [
        'id' => $id, 'company_id' => $company->id, 'room_id' => $room, 'direction' => 'outbound',
        'author_kind' => 'assistant', 'channel' => 'sms', 'body' => "Text zprávy {$status}.", 'status' => $status,
        'initiated_by' => 'reply', 'reply_to_id' => $replyTo, 'dispatch_after' => now()->subMinute(),
        'local_date' => '2026-11-05', 'send_window' => 'company', 'dispatched_room_id' => $dispatchedFrom,
    ]));

    return $id;
}

it('po sloučení přiřazeného člověka vrácení ukáže, co odešlo z jeho staré místnosti, a zastaví, co z ní čeká', function (int $merges) {
    $owner = CompanyDetailsApi::owner($this);
    $company = Companies::find($owner['company']);
    $person = People::create($company, 'Jana H.', '+420731000111');
    $source = Rooms::receive($company, new IncomingMessage('sms', 'test', 'first', 'Dotaz.', conversationKey: 'call'));
    $own = Rooms::sms($company, '+420731000111', 'Zpráva Jany.');
    $carried = mergedReturnOutbound($company, $source->roomId, $source->messageId, 'sent', dispatchedFrom: $own->roomId);
    $waiting = mergedReturnOutbound($company, $source->roomId, $source->messageId, 'queued');
    $undone = mergedReturnOutbound($company, $source->roomId, $source->messageId, 'undone');
    expect(CompanyActions::run($company, new AssignRoom($source->roomId, $person))->ok())->toBeTrue();
    $answered = mergedReturnOutbound($company, $own->roomId, $source->messageId, 'delivered', dispatchedFrom: $own->roomId);
    $maybe = mergedReturnOutbound($company, $own->roomId, $source->messageId, 'unknown', dispatchedFrom: $own->roomId);
    $queued = mergedReturnOutbound($company, $own->roomId, $source->messageId, 'queued');
    $unrelated = mergedReturnOutbound($company, $own->roomId, $own->messageId, 'queued');
    foreach (range(1, $merges) as $merge) {
        $into = People::create($company, 'Jana Horáková', "+42073100022{$merge}");
        $target = Rooms::sms($company, "+42073100022{$merge}", 'Píšu z jiného čísla.');
        People::merge($company, $person, $into);
        $person = $into;
    }

    $url = "/api/companies/{$company->id}/rooms/{$source->roomId}/assignment";
    $preview = $this->withToken($owner['token'])->getJson($url)->assertOk();
    $returned = $this->withToken($owner['token'])->withHeader('Idempotency-Key', (string) Str::uuid7())->deleteJson($url)->assertOk();

    foreach ([$preview, $returned] as $response) {
        expect($response->json('target_room_id'))->toBe($target->roomId)
            ->and($response->json('moved_count'))->toBe(2)
            ->and(array_column($response->json('sent_messages'), 'id'))->toEqualCanonicalizing([$carried, $answered])
            ->and(array_column($response->json('possibly_sent_messages'), 'id'))->toBe([$maybe])
            ->and(array_column($response->json('withdrawn_messages'), 'id'))->toBe([$queued]);
    }
    foreach ([$carried, $answered, $maybe, $queued, $unrelated] as $id) {
        expect(Rooms::message($company, $id)->room_id)->toBe($target->roomId);
    }
    foreach ([$source->messageId, $waiting, $undone] as $id) {
        expect(Rooms::message($company, $id)->room_id)->toBe($source->roomId);
    }
    expect(Rooms::message($company, $queued)->status)->toBe(OutboundStatus::Withdrawn)
        ->and(CompanyActions::run($company, new ClaimMessage($queued))->data['outcome'])->toBe('skipped')
        ->and(Rooms::message($company, $waiting)->status)->toBe(OutboundStatus::Queued)
        ->and(Rooms::message($company, $unrelated)->status)->toBe(OutboundStatus::Queued)
        ->and(CompanyActions::events($company, 'room.unassigned')[0]['payload']['reopened_input_ids'])->toBe([$source->messageId]);
})->with(['jedno sloučení' => [1], 'dvě sloučení za sebou' => [2]]);
