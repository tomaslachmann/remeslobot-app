<?php

use App\Domain\Actions\Actor;
use App\Domain\Assistant\Replies\HandoffTemplate;
use App\Domain\Company\Company;
use App\Domain\Rooms\Actions\OpenPersonRoom;
use App\Domain\Rooms\InitiatedBy;
use App\Domain\Rooms\Outbound\Actions\RequeueMessage;
use App\Domain\Rooms\Outbound\CustomerOutbox;
use App\Domain\Rooms\Outbound\Dispatch\Dispatcher;
use App\Domain\Rooms\Outbound\OutboundStatus;
use App\Domain\Rooms\Outbound\Templates\MessageTemplates;
use App\Domain\Rooms\Outbound\Tradesman\TradesmanMessages;
use App\Domain\Rooms\RoomMessage;
use Illuminate\Support\Str;
use Tests\Support\CleanDatabase;
use Tests\Support\Companies;
use Tests\Support\CompanyActions;
use Tests\Support\Outbound;
use Tests\Support\Outbound\TestTransport;
use Tests\Support\People;
use Tests\Support\Proposals;

/*
 * Zpráva člověku, který Báře nikdy nepsal, nese jméno řemeslníka a firmy (#1591, zakladatel 25. 11. 2026: „se jménem
 * řemeslníka a firmy ve zprávě“). Přes skutečného dispečera (`ClaimMessage`), kanál je e-mail s testovacím poskytovatelem.
 *
 * | situace | chování |
 * |---|---|
 * | řemeslník píše sám člověku bez jediné příchozí zprávy | na konci podpis „Jan Hájek, Hájek podlahy“ |
 * | zpráva Báry (šablona) člověku bez příchozí zprávy | oznámení AI nese i firmu: „… AI asistentka řemeslníka z firmy Hájek podlahy.“ |
 * | další zpráva po odeslané první | bez podpisu a bez firmy, jako dosud |
 * | po podepsané zprávě řemeslníka první zpráva Báry | jen oznámení AI bez firmy (člověk už ví, kdo píše) |
 * | první zpráva se neodeslala (poskytovatel ji odmítl) | představení nese další zpráva |
 * | nový pokus zprávy, o které se nevědělo, jestli došla | podpis jen jednou |
 * | člověk, který už psal | beze změny: podpis ani firma |
 */

uses(CleanDatabase::class);

beforeEach(function () {
    Outbound::registerTestModules();
    $this->company = Companies::create('Hájek podlahy');
    $this->tradesman = Actor::tradesman($this->company->id, Proposals::namedTradesman($this->company, 'Jan Hájek'));
    Outbound::at('2026-11-03 10:00');
});
afterEach(fn () => Outbound::resetClock());

const FIRST_OWN = 'Zítra v osm jsem u vás.';

const FIRST_SIGNED = FIRST_OWN."\n\nJan Hájek, Hájek podlahy";

const FIRST_HANDOFF = 'Tohle vám řekne řemeslník sám, napíšu mu to.';

/** Místnost člověka se zapsaným kontaktem, který nikdy nepsal. */
function firstContactRoom(Company $company): string
{
    return CompanyActions::string(CompanyActions::run($company, new OpenPersonRoom(People::create($company, 'Jan Novák', '+420731000111')))->data['room_id'] ?? null, 'Místnost nevznikla.');
}

/** Řemeslník píše sám do místnosti `$room` e-mailem. */
function firstContactOwn(mixed $test, string $room, string $text = FIRST_OWN): RoomMessage
{
    return Outbound::queued($test->company, app(TradesmanMessages::class)->write($test->tradesman, $room, $text, 'email', 'own:'.Str::uuid7()));
}

/** Bára pošle do místnosti `$room` e-mailem šablonu předání (zpráva bez příchozí zprávy jde jen vybraným kanálem). */
function firstContactAssistant(mixed $test, string $room): RoomMessage
{
    $content = new MessageTemplates([new HandoffTemplate])->render((new HandoffTemplate)->name());

    return Outbound::queued($test->company, app(CustomerOutbox::class)->send(Actor::assistant($test->company->id), $room, $content, InitiatedBy::Assistant, 'bara:'.Str::uuid7(), via: 'email', reachableOnly: true));
}

it('řemeslník píše sám člověku, který nikdy nepsal: první zpráva nese podpis se jménem a firmou, další už ne', function () {
    $room = firstContactRoom($this->company);
    $first = firstContactOwn($this, $room);
    Outbound::dispatch('2026-11-03 10:02');
    $second = firstContactOwn($this, $room);
    Outbound::dispatch('2026-11-03 10:04');

    expect(Outbound::message($this->company, $first->id))->status->toBe(OutboundStatus::Sent)->ai_disclosure->toBeFalse()->body->toBe(FIRST_SIGNED)
        ->and(Outbound::message($this->company, $second->id))->status->toBe(OutboundStatus::Sent)->body->toBe(FIRST_OWN);
});

it('zpráva Báry člověku, který nikdy nepsal: oznámení AI nese i firmu, další zpráva ani oznámení ne', function () {
    $room = firstContactRoom($this->company);
    $first = firstContactAssistant($this, $room);
    Outbound::dispatch('2026-11-03 10:02');
    $second = firstContactAssistant($this, $room);
    Outbound::dispatch('2026-11-03 10:04');

    expect(Outbound::message($this->company, $first->id))->ai_disclosure->toBeTrue()
        ->body->toBe('Dobrý den, jsem Bára, AI asistentka řemeslníka z firmy Hájek podlahy. '.FIRST_HANDOFF)
        ->and(Outbound::message($this->company, $second->id))->ai_disclosure->toBeFalse()->body->toBe('Dobrý den. '.FIRST_HANDOFF);
});

it('po podepsané zprávě řemeslníka dostane první zpráva Báry jen oznámení AI bez firmy', function () {
    $room = firstContactRoom($this->company);
    firstContactOwn($this, $room);
    Outbound::dispatch('2026-11-03 10:02');
    $bara = firstContactAssistant($this, $room);
    Outbound::dispatch('2026-11-03 10:04');

    expect(Outbound::message($this->company, $bara->id))->ai_disclosure->toBeTrue()
        ->body->toBe('Dobrý den, jsem Bára, AI asistentka řemeslníka. '.FIRST_HANDOFF);
});

it('první zpráva se neodeslala: představení nese další zpráva', function () {
    $room = firstContactRoom($this->company);
    TestTransport::$send = 'failed';
    $failed = firstContactOwn($this, $room);
    Outbound::dispatch('2026-11-03 10:02');
    TestTransport::$send = 'sent';
    $next = firstContactOwn($this, $room, 'Ozvu se zítra.');
    Outbound::dispatch('2026-11-03 10:04');

    expect(Outbound::message($this->company, $failed->id))->status->toBe(OutboundStatus::Failed)
        ->and(Outbound::message($this->company, $next->id))->status->toBe(OutboundStatus::Sent)->body->toBe("Ozvu se zítra.\n\nJan Hájek, Hájek podlahy");
});

it('nový pokus zprávy, o které se nevědělo, jestli došla, nese podpis jen jednou', function () {
    $room = firstContactRoom($this->company);
    $unknown = firstContactOwn($this, $room);
    TestTransport::$send = 'timeout';
    Outbound::dispatch('2026-11-03 10:02');
    foreach (range(1, Dispatcher::LOOKUPS + 2) as $minute) {
        Outbound::dispatch(sprintf('2026-11-03 10:%02d', $minute + 2));
    }
    $asked = Outbound::proposals($this->company)[0];
    TestTransport::$send = 'sent';
    Outbound::at('2026-11-03 10:30');
    Proposals::answer($this->company, $this->tradesman->id, $asked->id, ['decision' => 'approve']);
    $requeued = CompanyActions::run($this->company, new RequeueMessage($unknown->id, $asked->id));
    expect($requeued->ok())->toBeTrue((string) $requeued->reason);

    Outbound::dispatch('2026-11-03 10:33');

    expect(Outbound::message($this->company, $unknown->id))->attempt->toBe(2)->status->toBe(OutboundStatus::Sent)->body->toBe(FIRST_SIGNED);
});

it('člověk, který už psal, dostane zprávu řemeslníka i Báry beze změny', function () {
    $customer = Outbound::customer($this->company, 'email');
    $own = firstContactOwn($this, $customer['room']);
    Outbound::at('2026-11-03 10:00:10');
    $reply = Outbound::queued($this->company, Outbound::send($this->company, $customer['room'], new HandoffTemplate, InitiatedBy::Reply, $customer['input']));
    Outbound::dispatch('2026-11-03 10:02');

    expect(Outbound::message($this->company, $own->id))->body->toBe(FIRST_OWN)
        ->and(Outbound::message($this->company, $reply->id))->body->toBe('Dobrý den, jsem Bára, AI asistentka řemeslníka. '.FIRST_HANDOFF);
});
