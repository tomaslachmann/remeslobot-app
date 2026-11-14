<?php

use App\Domain\Actions\Actions;
use App\Domain\Actions\Actor;
use App\Domain\Actions\Ceiling\VerdictCeiling;
use App\Domain\Actions\Internal\MissingAggregate;
use App\Domain\Actions\Outcome;
use App\Domain\Rooms\Actions\AssignRoom;
use App\Domain\Rooms\InitiatedBy;
use App\Domain\Rooms\Outbound\Actions\RequeueMessage;
use App\Domain\Rooms\Outbound\OutboundStatus;
use App\Support\Tenancy\CompanyContext;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\Support\BusinessRegister\CompanyDetailsApi;
use Tests\Support\Companies;
use Tests\Support\Outbound;
use Tests\Support\Outbound\ReminderTemplate;
use Tests\Support\People;
use Tests\Support\Rooms;

/*
 * Příkaz nad ID jiné firmy (#756 A7, rozhodnutí zakladatele 14. 11. 2026): odmítnutí se zapíše
 * do záznamu příkazů jako ostatní odmítnutí (ADR 0038), navenek zůstává 404 (izolace firem).
 */

beforeEach(fn () => Outbound::registerTestModules());
afterEach(fn () => Outbound::resetClock());

/**
 * Záznamy příkazů typu `$type` firmy jako `[výsledek, kód]`.
 *
 * @return list<array{string, string|null}>
 */
function foreignIdInvocations(string $companyId, string $type): array
{
    return CompanyContext::run($companyId, fn () => DB::table('action_invocations')->where('command_type', $type)->orderBy('id')->get(['outcome', 'result'])
        ->map(fn (object $row) => [$row->outcome, json_decode((string) $row->result, true)['code'] ?? null])->all());
}

it('vlastník s člověkem jiné firmy dostane 404 a v záznamu příkazů zůstane odmítnutí not_found', function () {
    $owner = CompanyDetailsApi::owner($this);
    $room = Rooms::hiddenCall(Companies::find($owner['company']), 'a');
    $foreign = People::create(Companies::find(CompanyDetailsApi::owner($this)['company']), 'Petr', '+420731000222');

    $this->withToken($owner['token'])->withHeader('Idempotency-Key', (string) Str::uuid7())
        ->postJson("/api/companies/{$owner['company']}/rooms/{$room->roomId}/assignment", ['person_id' => $foreign])
        ->assertNotFound();

    expect(foreignIdInvocations($owner['company'], AssignRoom::class))->toBe([[Outcome::Rejected->value, MissingAggregate::CODE]])
        ->and(Rooms::room(Companies::find($owner['company']), (string) $room->roomId)->assigned_room_id)->toBeNull();
});

it('pod stropem verdiktu zákazník zprávy jiné firmy: 404 a odmítnutí not_found v záznamu příkazů', function () {
    $a = Companies::create('Hájek podlahy');
    $b = Companies::create('Novák střechy');
    Outbound::at('2026-11-03 10:00');
    $foreign = Outbound::queued($b, Outbound::send($b, Outbound::customer($b, 'sms')['room'], new ReminderTemplate, InitiatedBy::Assistant));
    $requeue = new RequeueMessage($foreign->id, (string) Str::uuid7());

    expect(fn () => app(Actions::class)->run(Actor::assistant($a->id)->under(VerdictCeiling::explicit()), $requeue))->toThrow(ModelNotFoundException::class)
        ->and(foreignIdInvocations($a->id, RequeueMessage::class))->toBe([[Outcome::Rejected->value, MissingAggregate::CODE]])
        ->and(foreignIdInvocations($b->id, RequeueMessage::class))->toBe([])
        ->and(Outbound::message($b, $foreign->id))->status->toBe(OutboundStatus::Queued)->attempt->toBe(1);
});

it('opakování se stejným klíčem přehraje uložené odmítnutí not_found zase jako 404, ne jako odmítnutí', function () {
    $a = Companies::create('Hájek podlahy');
    $room = (string) Rooms::hiddenCall($a, 'a')->roomId;
    $foreign = People::create(Companies::create('Novák střechy'), 'Petr', '+420731000222');
    $tradesman = Outbound::tradesman($a);
    $assign = fn () => app(Actions::class)->run($tradesman, new AssignRoom($room, $foreign), 'assign-1');

    expect($assign)->toThrow(ModelNotFoundException::class)
        ->and(fn () => app(Actions::class)->rejectedWith($tradesman, AssignRoom::class, 'assign-1', ['roomId' => $room, 'personId' => $foreign]))
        ->toThrow(ModelNotFoundException::class)
        ->and(foreignIdInvocations($a->id, AssignRoom::class))->toBe([[Outcome::Rejected->value, MissingAggregate::CODE]]);
});
