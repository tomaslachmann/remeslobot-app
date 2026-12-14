<?php

use App\Domain\Ai\FakeModel;
use App\Domain\Ai\Reply;
use App\Domain\Company\Company;
use App\Support\Tenancy\Connections;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Tests\Support\Actions\SetRawTimezone;
use Tests\Support\Appointments;
use Tests\Support\Assistant\ReplyTurns;
use Tests\Support\Assistant\TradesmanTurns;
use Tests\Support\Assistant\Turns;
use Tests\Support\CleanDatabase;
use Tests\Support\Companies;
use Tests\Support\CompanyActions;
use Tests\Support\Proposals;
use Tests\Support\Rooms;

/*
 * Časy v kontextu tahu jsou v pásmu firmy (#663), stejně jako `today` a výsledky nástrojů (#621):
 * obal vstupu, historie místnosti i čekající otázky. Okamžik zůstává stejný, mění se jen posun.
 * Tah zapisuje vlastní spojení mimo transakci testu, proto čistá databáze.
 */

uses(CleanDatabase::class);

beforeEach(fn () => TradesmanTurns::install());

/**
 * Zákazník napíše `$text` v čase testu (čas zprávy dává databáze, proto se přepíše) a proběhne tah
 * místnosti; vrátí místnost a model.
 *
 * @return array{string, FakeModel}
 */
function timezoneRoomTurn(Company $company, string $text): array
{
    $received = Rooms::sms($company, '+420777123456', $text);
    DB::connection(Connections::OWNER)->table('room_messages')->where('id', $received->messageId)->update(['created_at' => CarbonImmutable::now()]);
    $room = (string) $received->roomId;
    $model = FakeModel::swap([Reply::withText('Dobrý den, podívám se na to.'), ReplyTurns::forcedFails()]);
    Turns::run($company, $room);

    return [$room, $model];
}

/** @return array<string, mixed> místnost z kontextu tahu */
function timezoneRoom(FakeModel $model): array
{
    $system = $model->prompts()[0]->system;
    // Za místností může následovat další oddíl pokynu (co zákazníkovi mezitím odešlo); JSON místnosti končí prázdným řádkem.
    $json = explode("\n\n", explode("\n", substr($system, (int) strpos($system, 'Místnost, ve které')), 2)[1], 2)[0];

    return json_decode($json, true, flags: JSON_THROW_ON_ERROR)['room'];
}

it('místnost po půlnoci místního času: vstup, historie i čekající otázka mají datum a posun jako today', function (string $timezone, string $today, string $offset, string $hour) {
    $company = Companies::create('Hájek instalatérství');
    CompanyActions::run($company, new SetRawTimezone($timezone));
    $this->travelTo('2026-11-09T23:10:00Z');
    [$room] = timezoneRoomTurn($company, 'Dobrý den, kape mi kohoutek.');
    $this->travelTo('2026-11-09T23:20:00Z');
    $question = Proposals::question($company, $room);
    $this->travelTo('2026-11-09T23:30:00Z');

    [, $model] = timezoneRoomTurn($company, 'Můžete zítra?');

    $context = timezoneRoom($model);
    $inputs = json_decode(Turns::inputsOf($model->prompts()[0]), true, flags: JSON_THROW_ON_ERROR);
    expect($context['today'])->toBe($today)
        ->and($context['history'][0])->toMatchArray(['body' => 'Dobrý den, kape mi kohoutek.', 'received_at' => "{$today}T{$hour}:10:00{$offset}"])
        // První tah bez odpovědi předal místnost řemeslníkovi: i jeho otázka má posun firmy.
        ->and(array_column($context['pending_questions'], 'created_at', 'id'))->toMatchArray([$question => "{$today}T{$hour}:20:00{$offset}"])
        ->each->toEndWith($offset)
        ->and($inputs)->toHaveCount(1)
        ->and($inputs[0])->toMatchArray(['body' => 'Můžete zítra?', 'received_at' => "{$today}T{$hour}:30:00{$offset}"]);
})->with([
    'Praha' => ['Europe/Prague', '2026-11-10', '+01:00', '00'],
    'Tokio' => ['Asia/Tokyo', '2026-11-10', '+09:00', '08'],
    'UTC' => ['UTC', '2026-11-09', '+00:00', '23'],
]);

it('přes konec letního času má každý čas posun svého okamžiku, ne posun chvíle tahu', function () {
    // V Praze končí letní čas 25. 10. 2026: zpráva a otázka jsou z léta (+02:00), tah ze zimy (+01:00).
    $company = Companies::create('Hájek instalatérství');
    $this->travelTo('2026-10-24T10:00:00Z');
    [$room] = timezoneRoomTurn($company, 'Dobrý den, kape mi kohoutek.');
    $this->travelTo('2026-10-24T10:10:00Z');
    $question = Proposals::question($company, $room);
    $this->travelTo('2026-10-26T10:00:00Z');

    [, $model] = timezoneRoomTurn($company, 'Můžete zítra?');

    $context = timezoneRoom($model);
    $inputs = json_decode(Turns::inputsOf($model->prompts()[0]), true, flags: JSON_THROW_ON_ERROR);
    expect($context['history'][0])->toMatchArray(['body' => 'Dobrý den, kape mi kohoutek.', 'received_at' => '2026-10-24T12:00:00+02:00'])
        ->and(array_column($context['pending_questions'], 'created_at', 'id'))->toMatchArray([$question => '2026-10-24T12:10:00+02:00'])
        ->each->toEndWith('+02:00')
        ->and($inputs[0])->toMatchArray(['body' => 'Můžete zítra?', 'received_at' => '2026-10-26T11:00:00+01:00']);
});

it('rozhovor řemeslníka: vstup má stejný posun jako now', function () {
    $this->travelTo('2026-11-09T23:30:00Z');
    $scene = Appointments::scene();
    CompanyActions::run($scene->company, new SetRawTimezone('Asia/Tokyo'));

    $model = TradesmanTurns::ask($scene, 'Co mám zítra?', [Reply::withText('Zítra máš volno.')]);

    $inputs = json_decode(Turns::inputsOf($model->prompts()[0]), true, flags: JSON_THROW_ON_ERROR);
    expect($model->prompts()[0]->system)->toContain('"now": "2026-11-10T08:30:00+09:00"')
        ->and($inputs[0])->toMatchArray(['source' => 'app', 'received_at' => '2026-11-10T08:30:00+09:00', 'body' => 'Co mám zítra?']);
});
