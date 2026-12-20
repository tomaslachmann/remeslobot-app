<?php

use App\Domain\Actions\Actions;
use App\Domain\Actions\Actor;
use App\Domain\Ai\FakeModel;
use App\Domain\Ai\Reply;
use App\Domain\Assistant\Tools\ProposeHomeBase\ProposeHomeBaseTool;
use App\Domain\Company\Actions\SetHomeBase;
use App\Domain\Company\HomeBase\HomeBase;
use App\Domain\Company\Membership;
use App\Domain\Geocoding\AddressCandidate;
use App\Domain\Geocoding\Drivers\Fake\FakeGeocoding;
use App\Domain\Geocoding\GeocodedPlace;
use App\Domain\Location\GeoPoint;
use App\Domain\Proposals\Commands\SetHomeBase\SetHomeBaseCommand;
use App\Domain\Proposals\SettlementOutcome;
use App\Support\Tenancy\CompanyContext;
use Illuminate\Support\Facades\DB;
use Tests\Support\Appointments;
use Tests\Support\Assistant\ReplyTurns;
use Tests\Support\Assistant\TradesmanTurns;
use Tests\Support\Assistant\Turns;
use Tests\Support\CleanDatabase;
use Tests\Support\Proposals;
use Tests\Support\Rooms;

/*
 * Výchozí místo z rozhovoru (#870, UC-6): Bára ho navrhne nástrojem `propose_home_base` a zapíše ho až souhlas na kartě
 * (`set_home_base` → `SetHomeBase`). Geocoding běží před kartou, zápis po souhlasu ho nevolá. Model i geocoding jsou fake.
 *
 * | Situace | Výsledek |
 * |---|---|
 * | adresa, mapa nabídne návrhy | karta nevznikne, Bára dostane nabídku s place_id |
 * | adresa s potvrzeným place_id | karta „na mapě nalezeno“, po souhlasu uložené místo s odkazem na mapu |
 * | mapa místo nezná (`not_found`) | karta jen s adresou, Bára se doptá; po souhlasu adresa bez polohy |
 * | mapa neodpovídá (`unavailable`) | karta s adresou, Bára se nedoptává; po souhlasu adresa bez polohy |
 * | `place_id`, který mapa k adrese nenabídla | karta nevznikne, Bára dostane nabídku k adrese |
 * | místo je už takové | karta nevznikne a model ví proč |
 * | stejná adresa jako uložené místo s polohou, mapa neodpovídá | karta nevznikne, ověřené místo se nepřepíše |
 * | karta odmítnutá, nebo místo mezitím změněné jinde | uložené místo zůstane |
 * | tah zákazníka | adresu ani nástroj nedostane |
 */

uses(CleanDatabase::class);

const HOME_TOLD = 'Řevnice, Zahradní 12';

beforeEach(function () {
    TradesmanTurns::install();
    $this->scene = Appointments::scene();
    Turns::drainEvents();
    $this->geocoding = app(FakeGeocoding::class);
    $this->geocoding->add(new GeocodedPlace('place-revnice', 'Zahradní 12, 252 30 Řevnice, Česko', 'Zahradní 12', 'Řevnice', '252 30', 'Středočeský kraj', 'CZ', new GeoPoint(49.9, 14.2)));
    $this->geocoding->offer(HOME_TOLD, new AddressCandidate('place-revnice', 'Zahradní 12, Řevnice'));
    $this->propose = function (array $input) {
        $model = TradesmanTurns::ask($this->scene, 'Vyjíždím z Řevnic.', [Reply::withToolCall(ProposeHomeBaseTool::NAME, $input + ['place_id' => null], id: 'call_home'), Reply::withText('Hotovo.')]);
        Turns::drainEvents();

        return ReplyTurns::results($model)[0];
    };
    $this->cards = fn (): array => CompanyContext::run($this->scene->company->id, fn () => DB::table('proposals')->whereRaw("payload->'command'->>'type' = ?", [SetHomeBaseCommand::NAME])->orderBy('created_at')->get()
        ->map(fn (object $card) => ['id' => $card->id, 'outcome' => $card->outcome, 'payload' => json_decode($card->payload, true)])->all());
    $this->stored = fn (): array => CompanyContext::run($this->scene->company->id, function () {
        $membership = Membership::activeFor($this->scene->workerId);

        return [$membership->homeBase(), $membership->version];
    });
    $this->answer = function (string $decision): void {
        Proposals::answer($this->scene->company, $this->scene->workerId, ($this->cards)()[0]['id'], ['decision' => $decision]);
        Turns::drainEvents();
    };
});

afterEach(fn () => Turns::repairInserts());

it('potvrzený návrh z mapy: karta „na mapě nalezeno“, po souhlasu uložené místo s odkazem na mapu', function () {
    [$text, $error] = ($this->propose)(['address' => HOME_TOLD, 'place_id' => 'place-revnice']);
    [$card] = ($this->cards)();
    [, $version] = ($this->stored)();

    expect($error)->toBeFalse()
        ->and($text)->toContain('Místo se na mapě našlo.')
        ->and($card['payload']['text'])->toBe('Zapsat výchozí místo? '.HOME_TOLD.' (na mapě nalezeno).')
        ->and($card['payload']['command']['input'])->toEqual(['expected_version' => $version, 'address' => HOME_TOLD, 'place_id' => 'place-revnice', 'unlocated_reason' => null])
        ->and(($this->stored)()[0])->toBeNull();

    ($this->answer)('approve');

    [$invocation] = CompanyContext::run($this->scene->company->id, fn () => DB::table('action_invocations')->where('command_type', SetHomeBase::class)->get()->all());
    expect([$invocation->actor_kind, $invocation->actor_id, $invocation->outcome])->toBe(['tradesman', $this->scene->workerId, 'ok'])
        ->and(($this->stored)())->toEqual([new HomeBase(HOME_TOLD, 'place-revnice'), $version + 1]);
});

it('adresa, ke které mapa nabídne návrhy, kartu nezaloží; s potvrzeným place_id ano', function () {
    [$offer, $error] = ($this->propose)(['address' => HOME_TOLD]);

    expect($error)->toBeFalse()
        ->and($offer)->toContain('place-revnice')->toContain('Zahradní 12, Řevnice')
        ->and(($this->cards)())->toBe([])
        ->and($this->geocoding->queries())->toBe([HOME_TOLD])
        ->and($this->geocoding->placeQueries())->toBe([]);

    [$confirmed] = ($this->propose)(['address' => HOME_TOLD, 'place_id' => 'place-revnice']);

    expect($confirmed)->toContain('Místo se na mapě našlo.')->and(($this->cards)())->toHaveCount(1);
});

it('místo, které mapa nezná: karta jen s adresou, Bára se doptá, po souhlasu je adresa uložená bez polohy', function () {
    [$text, $error] = ($this->propose)(['address' => 'Někde za lesem']);
    [$card] = ($this->cards)();

    expect($error)->toBeFalse()
        ->and($text)->toContain('nenašlo')->toContain('jednou se zeptej na upřesnění')
        ->and($card['payload']['text'])->toBe('Zapsat výchozí místo? Někde za lesem (na mapě nenalezeno, zapíše se jen adresa).')
        ->and($card['payload']['command']['input'])->toMatchArray(['place_id' => null, 'unlocated_reason' => 'not_found']);

    ($this->answer)('approve');

    expect(($this->stored)()[0])->toEqual(new HomeBase('Někde za lesem'));
});

it('když mapa neodpovídá, karta nese adresu, Bára se nedoptává a po souhlasu je adresa uložená bez polohy', function (?string $placeId) {
    $this->geocoding->unavailable();

    [$text, $error] = ($this->propose)(['address' => HOME_TOLD, 'place_id' => $placeId]);
    [$card] = ($this->cards)();

    expect($error)->toBeFalse()
        ->and($text)->toContain('ověřit nejde')->toContain('nedoptávej')->not->toContain('jednou se zeptej na upřesnění')
        ->and($card['payload']['command']['input'])->toMatchArray(['place_id' => null, 'unlocated_reason' => 'unavailable']);

    ($this->answer)('approve');

    expect(($this->stored)()[0])->toEqual(new HomeBase(HOME_TOLD));
})->with(['bez návrhu' => [null], 's návrhem' => ['place-revnice']]);

it('místo, které už člen má, kartu nezaloží a čekající kartu s jiným místem stáhne', function () {
    ($this->propose)(['address' => HOME_TOLD, 'place_id' => 'place-revnice']);
    ($this->answer)('approve');

    [$text, $error] = ($this->propose)(['address' => HOME_TOLD, 'place_id' => 'place-revnice']);
    expect($error)->toBeTrue()->and($text)->toContain('není co měnit');

    ($this->propose)(['address' => 'Dílna, Polní 3, Dobříš']);
    [$text, $error] = ($this->propose)(['address' => HOME_TOLD, 'place_id' => 'place-revnice']);

    expect($error)->toBeFalse()->and($text)->toContain('stáhla')
        ->and(array_column(($this->cards)(), 'outcome'))->toBe([SettlementOutcome::Approved->value, SettlementOutcome::Withdrawn->value]);
});

it('odmítnutá karta, nebo místo změněné jinde mezitím, uložené místo nezmění', function () {
    ($this->propose)(['address' => HOME_TOLD, 'place_id' => 'place-revnice']);
    ($this->answer)('decline');

    expect(($this->stored)()[0])->toBeNull()
        ->and(($this->cards)()[0]['outcome'])->toBe(SettlementOutcome::Declined->value);

    ($this->propose)(['address' => HOME_TOLD, 'place_id' => 'place-revnice']);
    $other = new HomeBase('Dílna, Polní 3, Dobříš');
    app(Actions::class)->run(Actor::tradesman($this->scene->company->id, $this->scene->workerId), new SetHomeBase($other, ($this->stored)()[1]));
    Proposals::answer($this->scene->company, $this->scene->workerId, ($this->cards)()[1]['id'], ['decision' => 'approve']);
    Turns::drainEvents();

    // Karta vznikla nad starší verzí členství: nepřepíše novější místo.
    expect(($this->stored)()[0])->toEqual($other);
});

it('prázdná adresa kartu nezaloží', function () {
    [$text, $error] = ($this->propose)(['address' => '  ']);

    expect($error)->toBeTrue()->and($text)->toContain('chybí adresa')->and(($this->cards)())->toBe([]);
});

it('tah zákazníka nedostane adresu ani nástroj výchozího místa', function () {
    ($this->propose)(['address' => HOME_TOLD, 'place_id' => 'place-revnice']);
    ($this->answer)('approve');
    $room = (string) Rooms::sms($this->scene->company, '+420777123456', 'Můžete mi odvézt starý kotel?')->roomId;
    $model = FakeModel::swap([Reply::withText('Zeptám se.'), ReplyTurns::forcedFails()]);

    Turns::run($this->scene->company, $room);

    $seen = print_r($model->prompts(), true);
    expect($model->prompts())->not->toBe([])
        ->and($seen)->not->toContain(ProposeHomeBaseTool::NAME)
        ->not->toContain('Zahradní')
        ->not->toContain('Řevnice')
        ->not->toContain('place-revnice');
});

it('place_id, který mapa k adrese nenabídla, kartu nezaloží: Bára dostane nabídku k adrese', function () {
    $this->geocoding->add(new GeocodedPlace('place-jinde', 'Dlouhá 1, Brno', 'Dlouhá 1', 'Brno', '602 00', 'Jihomoravský kraj', 'CZ', new GeoPoint(49.2, 16.6)));

    [$text, $error] = ($this->propose)(['address' => HOME_TOLD, 'place_id' => 'place-jinde']);

    expect($error)->toBeFalse()
        ->and($text)->toContain('place-revnice')->not->toContain('place-jinde')
        ->and(($this->cards)())->toBe([])
        ->and($this->geocoding->placeQueries())->toBe([]);
});

it('stejná adresa jako uložené místo s polohou a mapa neodpovídá: karta nevznikne a ověřené místo zůstane', function () {
    ($this->propose)(['address' => HOME_TOLD, 'place_id' => 'place-revnice']);
    ($this->answer)('approve');
    $this->geocoding->unavailable();

    [$text, $error] = ($this->propose)(['address' => HOME_TOLD]);

    expect($error)->toBeTrue()->and($text)->toContain('není co měnit')
        ->and(($this->stored)()[0])->toEqual(new HomeBase(HOME_TOLD, 'place-revnice'))
        ->and(($this->cards)())->toHaveCount(1);
});
