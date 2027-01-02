<?php

use App\Domain\Actions\Actor;
use App\Domain\Actions\IdempotencyKeyConflict;
use App\Domain\Actions\Outcome;
use App\Domain\Proposals\Actions\RaiseProposal;
use App\Domain\Proposals\Informing\About;
use App\Domain\Proposals\Proposals as DomainProposals;
use App\Domain\Proposals\ProposalStatus;
use App\Domain\Proposals\TurnKey;
use Carbon\CarbonImmutable;
use Illuminate\Database\QueryException;
use Illuminate\Support\Str;
use Tests\Support\Actions\InsertRow;
use Tests\Support\Companies;
use Tests\Support\People;
use Tests\Support\Proposals;
use Tests\Support\TickingClock;

beforeEach(fn () => Proposals::registerTestModules());

it('návrh každého druhu vznikne čekající, s otiskem obsahu a původem v tahu', function (string $type, array $payload, ?string $followUp, ?int $hours) {
    [$a] = Companies::two();
    $room = Proposals::room($a);
    $turnId = (string) Str::uuid7();

    $result = Proposals::raise($a, $type, $payload, $room, TurnKey::call($turnId, 2, 1));
    $proposal = Proposals::load($a, Proposals::id($result));

    expect($result->outcome)->toBe(Outcome::Ok)
        ->and($proposal->status)->toBe(ProposalStatus::Pending)
        ->and($proposal->type)->toBe($type)
        ->and($proposal->subject_id)->toBe($room)
        ->and($proposal->payload)->toBe($payload)
        ->and($proposal->payload_hash)->toBe($result->data['payload_hash'])->toMatch('/^[0-9a-f]{64}$/')
        ->and($proposal->idempotency_key)->toBe("turn:{$turnId}:2:1")
        ->and($proposal->agent_version)->toBe('test-1')
        ->and($proposal->tool_call_id)->toStartWith('toolu_')
        ->and($proposal->follow_up)->toBe($followUp)
        ->and($proposal->follow_up_at?->diffInHours($proposal->created_at, true))->toBe($hours === null ? null : (float) $hours)
        ->and(People::events($a, 'proposal.'))->toBe([[
            'type' => 'proposal.raised',
            'aggregate_id' => $proposal->id,
            'payload' => ['turn_id' => $proposal->turn_id, 'subject_id' => $room, 'requires_signature' => false],
        ]]);
})->with([
    'oznámení' => ['notice', ['text' => 'Novák zaplatil zálohu.'], null, null],
    'otázka' => ['question', ['kind' => 'text', 'text' => 'Kdy můžeš k Novákům?', 'options' => ['zítra', 'v pátek']], 'remind_once', 2],
    'schválení' => ['approval', ['text' => 'Poslat?', 'command' => ['type' => 'test_command', 'input' => []]], 'offer_cancel', 24],
    // Klíče v pořadí, jak je vrací jsonb (délka, pak abeceda).
    'otázka s předáním z tahu' => ['question', [
        'kind' => 'handoff',
        'reason' => 'retries_exhausted',
        'last_input_id' => '01a19d9d-c08c-73f4-b6b1-fc00da0f5d69',
        'pending_tools' => [['reply_seq' => 1, 'tool_name' => 'lookup', 'tool_index' => 0]],
        'after_input_id' => null,
        'customer_notified' => true,
    ], 'remind_once', 2],
]);

it('lhůta navazujícího kroku se měří od vzniku návrhu, i když hodiny během založení běží (#395)', function () {
    [$a] = Companies::two();
    $room = Proposals::room($a);
    // Každé čtení hodin je o sekundu dál: dvě čtení by lhůtu zkrátila o celou sekundu.
    TickingClock::immutable(CarbonImmutable::parse('2026-11-04 09:00:00'));

    try {
        $proposal = Proposals::load($a, Proposals::id(Proposals::raise($a, 'approval', ['text' => 'Poslat?', 'command' => ['type' => 'test_command', 'input' => []]], $room)));
    } finally {
        TickingClock::reset();
    }

    expect($proposal->follow_up_at?->diffInSeconds($proposal->created_at, true))->toBe(24.0 * 3600)
        ->and($proposal->updated_at?->toIso8601String())->toBe($proposal->created_at?->toIso8601String());
});

it('otisk obsahu nezávisí na pořadí klíčů', function () {
    [$a] = Companies::two();
    $room = Proposals::room($a);

    $first = Proposals::raise($a, 'approval', ['text' => 'Poslat?', 'command' => ['type' => 'test_command', 'input' => []]], $room);
    $second = Proposals::raise($a, 'approval', ['command' => ['input' => [], 'type' => 'test_command'], 'text' => 'Poslat?'], $room);

    expect($first->data['payload_hash'])->toBe($second->data['payload_hash'])
        ->and($first->data['proposal_id'])->not->toBe($second->data['proposal_id']);
});

it('druhý návrh se stejným klíčem tahu nevznikne: opakování vrátí uložený návrh', function () {
    [$a] = Companies::two();
    $room = Proposals::room($a);
    $key = TurnKey::call((string) Str::uuid7(), 3, 0);
    $proposal = Proposals::make('notice', ['text' => 'Novák zaplatil zálohu.'], $room, $key);

    $first = Proposals::send($a, $proposal);
    $again = Proposals::send($a, $proposal);

    expect($again->replayed)->toBeTrue()
        ->and($again->data['proposal_id'])->toBe($first->data['proposal_id'])
        ->and(People::count($a, 'proposals'))->toBe(1);
});

it('stejný klíč tahu pro jiný návrh je chyba, ne druhý návrh', function () {
    [$a] = Companies::two();
    $room = Proposals::room($a);
    $key = TurnKey::call((string) Str::uuid7(), 1, 0);
    Proposals::raise($a, 'notice', ['text' => 'První.'], $room, $key);

    expect(fn () => Proposals::raise($a, 'notice', ['text' => 'Jiný.'], $room, $key))->toThrow(IdempotencyKeyConflict::class)
        ->and(People::count($a, 'proposals'))->toBe(1);
});

it('databáze drží klíč návrhu unikátní ve firmě i mimo idempotenci příkazu', function () {
    [$a] = Companies::two();
    $room = Proposals::room($a);
    $id = Proposals::id(Proposals::raise($a, 'notice', ['text' => 'První.'], $room, 'turn:x:1:0'));
    $row = Proposals::load($a, $id)->getAttributes();

    expect(fn () => People::run($a, new InsertRow('proposals', [...$row, 'id' => (string) Str::uuid7()])))
        ->toThrow(QueryException::class, 'proposals_company_id_idempotency_key_unique');
});

it('klíč tahu má tvar turn:{turn_id}:{krok}:{index}, závěrečný text turn:{turn_id}:final', function () {
    expect(TurnKey::call('t1', 4, 2))->toBe('turn:t1:4:2')
        ->and(TurnKey::final('t1'))->toBe('turn:t1:final')
        ->and(TurnKey::turnId('turn:t1:4:2'))->toBe('t1')
        ->and(TurnKey::turnId('outbound:m1:resend'))->toBeNull();
});

const HANDOFF_PAYLOAD = [
    'kind' => 'handoff',
    'reason' => 'tool_limit',
    'after_input_id' => null,
    'last_input_id' => '01a19d9d-c08c-73f4-b6b1-fc00da0f5d69',
    'pending_tools' => [],
    'customer_notified' => false,
];

it('neplatný návrh nevznikne a parťák dostane kód důvodu', function (string $type, array $payload, string $code, bool $signed = false) {
    [$a] = Companies::two();
    $room = Proposals::room($a);

    $result = Proposals::raise($a, $type, $payload, $room, requiresSignature: $signed);

    expect($result->outcome)->toBe(Outcome::Rejected)
        ->and($result->data['code'])->toBe($code)
        ->and(People::count($a, 'proposals'))->toBe(0);
})->with([
    'neznámý druh' => ['proposal', ['text' => 'x'], 'unknown_type'],
    'oznámení bez textu' => ['notice', ['text' => ' '], 'invalid_payload'],
    'pole navíc' => ['notice', ['text' => 'x', 'price' => 1], 'invalid_payload'],
    'otázka s opakovanou možností' => ['question', ['kind' => 'text', 'text' => 'Kdy?', 'options' => ['zítra', 'zítra']], 'invalid_payload'],
    'schválení bez příkazu' => ['approval', ['text' => 'Poslat?'], 'invalid_payload'],
    'neznámý příkaz' => ['approval', ['text' => 'Poslat?', 'command' => ['type' => 'issue_invoice', 'input' => []]], 'invalid_payload'],
    'neplatný vstup příkazu' => ['approval', ['text' => 'Poslat?', 'command' => ['type' => 'test_command', 'input' => ['x' => 1]]], 'invalid_payload'],
    'podpis u otázky' => ['question', ['kind' => 'text', 'text' => 'Kdy?'], 'signature_not_applicable', true],
    'předání s volným textem' => ['question', [...HANDOFF_PAYLOAD, 'text' => 'Zákazník chtěl termín.'], 'invalid_payload'],
    'předání s neplatným odkazem na vstup' => ['question', [...HANDOFF_PAYLOAD, 'last_input_id' => 'zprava-1'], 'invalid_payload'],
    'předání s důvodem mimo tvar jména' => ['question', [...HANDOFF_PAYLOAD, 'reason' => 'Model selhal.'], 'invalid_payload'],
    'předání s čekajícím nástrojem bez jména' => ['question', [...HANDOFF_PAYLOAD, 'pending_tools' => [['reply_seq' => 1, 'tool_index' => 0]]], 'invalid_payload'],
    'otázka bez druhu obsahu' => ['question', ['text' => 'Kdy?'], 'invalid_payload'],
    'otázka s neznámým druhem obsahu' => ['question', ['kind' => 'attachment', 'text' => 'Kdy?'], 'invalid_payload'],
    'odpověď zákazníkovi s cizím polem' => ['approval', ['text' => 'Poslat?', 'command' => ['type' => 'customer_reply', 'input' => ['room_id' => 'x', 'initiated_by' => 'reply', 'reply' => [], 'reply_to_input_id' => null]]], 'invalid_payload'],
    'odpověď zákazníkovi bez vstupu, na který odpovídá' => ['approval', ['text' => 'Poslat?', 'command' => ['type' => 'customer_reply', 'input' => ['initiated_by' => 'reply', 'reply' => []]]], 'invalid_payload'],
    'odpověď zákazníkovi s neplatným vstupem' => ['approval', ['text' => 'Poslat?', 'command' => ['type' => 'customer_reply', 'input' => ['initiated_by' => 'reply', 'reply' => [], 'reply_to_input_id' => 'zprava-1']]], 'invalid_payload'],
    'odpověď s tvrzeními bez zprávy, na kterou odpovídá' => ['approval', ['text' => 'Poslat?', 'command' => ['type' => 'customer_reply', 'input' => ['initiated_by' => 'reply', 'reply' => ['text' => 'Vyjde to od 350 Kč/m².', 'claims' => [['kind' => 'price']]], 'reply_to_input_id' => null]]], 'invalid_payload'],
]);

it('podpis určuje příkaz: příkaz s penězi ho vyžaduje, i když ho volající nežádá; příznak volajícího podpis jen přidá', function (string $command, bool $requested, bool $required) {
    [$a] = Companies::two();

    $approval = Proposals::approval($a, Proposals::room($a), ['type' => $command, 'input' => []], requiresSignature: $requested);

    expect(Proposals::load($a, $approval)->requires_signature)->toBe($required)
        ->and(People::events($a, 'proposal.raised')[0]['payload']['requires_signature'])->toBe($required);
})->with([
    'peníze bez žádosti' => ['test_money', false, true],
    'peníze se žádostí' => ['test_money', true, true],
    'bez peněz se žádostí' => ['test_command', true, true],
    'bez peněz bez žádosti' => ['test_command', false, false],
]);

it('odpověď zákazníkovi patří do místnosti: u jiného subjektu návrh nevznikne', function () {
    [$a] = Companies::two();

    $result = Proposals::raise($a, 'approval', ['text' => 'Poslat?', 'command' => ['type' => 'customer_reply', 'input' => [
        'initiated_by' => 'reply', 'reply' => [], 'reply_to_input_id' => null,
    ]]], (string) Str::uuid7(), subjectType: 'test_subject');

    expect($result->data['code'])->toBe('invalid_subject')
        ->and(People::count($a, 'proposals'))->toBe(0);
});

it('neznámý subjekt návrh odmítne', function () {
    [$a] = Companies::two();

    $result = app(DomainProposals::class)->raise(Actor::assistant($a->id), new RaiseProposal(
        'notice', 'invoice', (string) Str::uuid7(), ['text' => 'x'], 'turn:y:1:0',
        about: About::noArea(),
    ));

    expect($result->data['code'])->toBe('unknown_subject');
});
