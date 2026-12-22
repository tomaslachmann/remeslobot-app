<?php

use App\Domain\Actions\Actor;
use App\Domain\Rooms\Outbound\OutboundStatus;
use App\Domain\Rooms\Outbound\Settings\SetInitiationWindow;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Database\QueryException;
use Illuminate\Support\Str;
use Tests\Support\Actions\InsertRow;
use Tests\Support\Companies;
use Tests\Support\CompanyActions;
use Tests\Support\Outbound;

/*
 * Odchozí zprávy a nastavení tichých hodin jsou data firmy (ADR 0038): firma A proti ID firmy B
 * dostane 404, RLS je zapnutá, události nenesou osobní údaje (ADR 0040).
 */

beforeEach(fn () => Outbound::registerTestModules());
afterEach(fn () => Outbound::resetClock());

it('firma A nevrátí zprávu firmy B: její ID u ní neexistuje (404)', function () {
    [$a, $b] = Companies::two();
    Outbound::at('2026-11-03 10:00');
    $message = Outbound::initiated($b);

    expect(fn () => Outbound::undo($a, $message->id))->toThrow(ModelNotFoundException::class)
        ->and(Outbound::message($b, $message->id)->status)->toBe(OutboundStatus::Queued);
});

it('firma B nevidí odchozí zprávy ani nastavení tichých hodin firmy A', function () {
    [$a, $b] = Companies::two();
    Outbound::at('2026-11-03 10:00');
    Outbound::initiated($a);
    Outbound::window($a, [1 => [['09:00', '17:00']]]);

    expect(CompanyActions::count($b, 'room_messages'))->toBe(0)
        ->and(CompanyActions::count($b, 'rule_versions'))->toBe(0)
        ->and(CompanyActions::events($b, 'room.message_'))->toBe([])
        ->and(CompanyActions::count($a, 'rule_versions'))->toBe(1);
});

it('nastavení tichých hodin s firmou B nejde zapsat za firmu A', function () {
    [$a, $b] = Companies::two();

    expect(fn () => CompanyActions::run($a, new InsertRow('outbound_settings', ['id' => (string) Str::uuid7(), 'company_id' => $b->id])))
        ->toThrow(QueryException::class);
});

it('okno tichých hodin mění jen řemeslník: parťák ani systém ho nezmění a neplatné okno je odmítnutí', function () {
    $a = Companies::create('Hájek podlahy');
    $week = [1 => [['09:00', '17:00']]];

    // Parťák bez uživatele je strana zákazníka: pravidla mu odmítne už třída rizika (#212).
    expect(Outbound::window($a, $week, Actor::assistant($a->id))->data['code'] ?? null)->toBe('forbidden_for_customer')
        ->and(Outbound::window($a, $week, Actor::assistantFor($a->id, (string) Outbound::tradesman($a)->id))->data['code'] ?? null)->toBe('tradesman_only')
        ->and(CompanyActions::run($a, new SetInitiationWindow($week))->data['code'] ?? null)->toBe('tradesman_only')
        ->and(Outbound::window($a, [1 => [['18:00', '09:00']]])->data['code'] ?? null)->toBe('invalid_initiation_window')
        ->and(CompanyActions::count($a, 'rule_versions'))->toBe(0);
});

it('okno je dohoda firmy: změna platnou dohodu nahradí, stejné okno nic nezmění', function () {
    $a = Companies::create('Hájek podlahy');
    $tradesman = Outbound::tradesman($a);
    $week = [1 => [['09:00', '17:00']]];

    $first = Outbound::window($a, $week, $tradesman);
    $same = Outbound::window($a, $week, $tradesman);
    $changed = Outbound::window($a, [1 => [['08:00', '17:00']]], $tradesman);
    $events = CompanyActions::events($a, 'rule.');

    expect($same->data['rule_version_id'])->toBe($first->data['rule_version_id'])
        ->and($changed->data['rule_version_id'])->not->toBe($first->data['rule_version_id'])
        ->and(array_column(array_column($events, 'payload'), 'supersedes_id'))->toBe([null, $first->data['rule_version_id']])
        ->and(array_column(array_column($events, 'payload'), 'kind'))->toBe(['initiation_window', 'initiation_window'])
        ->and(CompanyActions::events($a, 'outbound.'))->toBe([])
        ->and(CompanyActions::count($a, 'outbound_settings'))->toBe(0);
});

it('události odchozí zprávy nenesou text ani adresáta', function () {
    $a = Companies::create('Hájek podlahy');
    Outbound::at('2026-11-03 10:00');
    $message = Outbound::initiated($a);
    Outbound::dispatch('2026-11-03 10:01');
    $events = CompanyActions::events($a, 'room.message_');

    // Příchozí zpráva zákazníka před ní má příjem a karanténu (#1758).
    expect(array_column($events, 'type'))->toBe(['room.message_received', 'room.message_screened', 'room.message_queued', 'room.message_status_changed', 'room.message_status_changed'])
        ->and($events[2]['payload'])->toEqual(['room_id' => $message->room_id, 'person_id' => Outbound::roomPerson($a, $message->room_id), 'channel' => 'sms', 'initiated_by' => 'assistant', 'author' => 'assistant'])
        ->and(array_column(array_column(array_slice($events, 3), 'payload'), 'status'))->toBe(['dispatching', 'sent'])
        ->and($events)->toContainNoPersonalData(['Jan Novák', '+420731000111', $message->body]);
});
