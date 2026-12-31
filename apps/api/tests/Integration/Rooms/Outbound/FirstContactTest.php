<?php

use App\Domain\Actions\Actor;
use App\Domain\Assistant\Replies\HandoffTemplate;
use App\Domain\Company\Company;
use App\Domain\Company\Persona\AssistantGender;
use App\Domain\Company\Persona\AssistantPersona;
use App\Domain\Company\Persona\TradesmanAddress;
use App\Domain\Rooms\Actions\OpenPersonRoom;
use App\Domain\Rooms\InitiatedBy;
use App\Domain\Rooms\Outbound\Actions\RequeueMessage;
use App\Domain\Rooms\Outbound\ApprovedReply;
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
use Tests\Support\Persona\FixedPersonas;
use Tests\Support\Proposals;
use Tests\Support\Users\NamedMembers;

/*
 * Zpráva Báry člověku, který jí nikdy nepsal, nese jméno řemeslníka a firmy (#1591, zakladatel 25. 11. 2026: „jen na
 * pokyn nebo po souhlasu řemeslníka na kartě, se jménem řemeslníka a firmy ve zprávě“). Přes skutečného dispečera
 * (`ClaimMessage`); e-mail má testovacího poskytovatele, SMS fake ovladač.
 *
 * | situace | chování |
 * |---|---|
 * | zpráva Báry (šablona, karta s jejími slovy) člověku bez příchozí zprávy | oznámení AI: „… AI asistentka pana Hájka z firmy Hájek podlahy.“ |
 * | parťák muž / zastupovaný bez tvarů jména | „AI asistent pana Hájka z firmy …“ / „AI asistentka řemeslníka z firmy …“ |
 * | firma se jmenuje přesně jako zastupovaný (OSVČ z ARES) | firma se vynechá: „… AI asistentka pana Hájka.“ |
 * | další zpráva Báry v témže kanálu | jen pozdrav „Dobrý den.“, jako dosud |
 * | první zpráva v dalším kanálu (SMS, pak e-mail) | oznámení s firmou znovu, oznámení AI platí po kanálech |
 * | řemeslník píše sám nebo schválí kartu se svými slovy | odejde přesně, jak ji viděl; první zpráva Báry potom oznámení s firmou nese |
 * | člověk už psal (kterýmkoli kanálem) | oznámení beze firmy, jako dosud |
 * | první zpráva Báry se neodeslala | oznámení s firmou nese další |
 * | nový pokus zprávy, o které se nevědělo, jestli došla | oznámení jen jednou |
 */

uses(CleanDatabase::class);

beforeEach(function () {
    Outbound::registerTestModules();
    $this->company = Companies::create('Hájek podlahy');
    $this->tradesman = Actor::tradesman($this->company->id, NamedMembers::add($this->company, 'Jan Hájek', 'male', NamedMembers::HAJEK)->id);
    Outbound::at('2026-11-03 10:00');
});
afterEach(fn () => Outbound::resetClock());

const FIRST_CONTACT_HANDOFF = 'Tohle vám řekne pan Hájek sám, napíšu mu to.';

const FIRST_CONTACT_INTRODUCED = 'Dobrý den, jsem Bára, AI asistentka pana Hájka z firmy Hájek podlahy. '.FIRST_CONTACT_HANDOFF;

/** Místnost člověka se zapsaným kontaktem, který nikdy nepsal. */
function firstContactRoom(Company $company): string
{
    return CompanyActions::string(CompanyActions::run($company, new OpenPersonRoom(People::create($company, 'Jan Novák', '+420731000111')))->data['room_id'] ?? null, 'Místnost nevznikla.');
}

/** Řemeslník píše sám („Píšu sám“) do místnosti `$room`. */
function firstContactOwn(mixed $test, string $room, string $text): RoomMessage
{
    return Outbound::queued($test->company, app(TradesmanMessages::class)->write($test->tradesman, $room, $text, 'email', 'own:'.Str::uuid7()));
}

/** Bára sama (Hlídač, šablona) pošle do místnosti `$room` šablonu předání kanálem `$via`. */
function firstContactAssistant(mixed $test, string $room, string $via = 'email'): RoomMessage
{
    $content = new MessageTemplates([new HandoffTemplate])->render((new HandoffTemplate)->name());

    return Outbound::queued($test->company, app(CustomerOutbox::class)->send(Actor::assistant($test->company->id), $room, $content, InitiatedBy::Assistant, null, 'bara:'.Str::uuid7(), via: $via, reachableOnly: true));
}

/** Řemeslník schválí kartu se zprávou `$text`: jeho diktát (`$dictated`), nebo slova Báry. */
function firstContactCard(mixed $test, string $room, string $text, bool $dictated): RoomMessage
{
    $proposal = Proposals::approval($test->company, $room, ['type' => 'customer_reply', 'input' => ['initiated_by' => 'tradesman', 'reply' => ['text' => $text], 'reply_to_input_id' => null]]);
    $reply = new ApprovedReply($proposal, ['text' => $text], (string) $test->tradesman->id, writtenByTradesman: $dictated);

    return Outbound::queued($test->company, app(CustomerOutbox::class)->send(Actor::assistant($test->company->id), $room, $reply, InitiatedBy::Tradesman, null, 'card:'.Str::uuid7(), via: 'email', reachableOnly: true));
}

it('zpráva Báry člověku, který nikdy nepsal: oznámení AI se jménem řemeslníka a firmou, další zpráva jen pozdrav', function () {
    $room = firstContactRoom($this->company);
    $first = firstContactAssistant($this, $room);
    Outbound::dispatch('2026-11-03 10:02');
    $second = firstContactAssistant($this, $room);
    Outbound::dispatch('2026-11-03 10:04');

    expect(Outbound::message($this->company, $first->id))->status->toBe(OutboundStatus::Sent)->ai_disclosure->toBeTrue()->body->toBe(FIRST_CONTACT_INTRODUCED)
        ->and(Outbound::message($this->company, $second->id))->ai_disclosure->toBeFalse()->body->toBe('Dobrý den. '.FIRST_CONTACT_HANDOFF);
});

it('parťák muž: „AI asistent pana Hájka z firmy …“', function () {
    FixedPersonas::use(new AssistantPersona('Karel', AssistantGender::Male, TradesmanAddress::Informal));
    $first = firstContactAssistant($this, firstContactRoom($this->company));
    Outbound::dispatch('2026-11-03 10:02');

    expect(Outbound::message($this->company, $first->id)->body)->toBe('Dobrý den, jsem Karel, AI asistent pana Hájka z firmy Hájek podlahy. '.FIRST_CONTACT_HANDOFF);
});

it('zastupovaný bez tvarů jména: firma zůstane u zástupného slova', function () {
    $company = Companies::create('Hájek podlahy');
    NamedMembers::add($company, 'Jan Hájek', 'male', null);
    $this->company = $company;
    $first = firstContactAssistant($this, firstContactRoom($company));
    Outbound::dispatch('2026-11-03 10:02');

    expect(Outbound::message($company, $first->id)->body)->toBe('Dobrý den, jsem Bára, AI asistentka řemeslníka z firmy Hájek podlahy. Tohle vám řekne řemeslník sám, napíšu mu to.');
});

it('firma pojmenovaná jako zastupovaný (OSVČ z ARES) se vynechá jen při přesné shodě a se známým jménem', function (string $name, ?array $forms, string $disclosure) {
    $this->company = Companies::create($name);
    NamedMembers::add($this->company, 'Jan Hájek', 'male', $forms);
    $first = firstContactAssistant($this, firstContactRoom($this->company));
    Outbound::dispatch('2026-11-03 10:02');

    expect(Str::before(Outbound::message($this->company, $first->id)->body, ' Tohle'))->toBe($disclosure);
})->with([
    'firma = jméno' => ['Jan Hájek', NamedMembers::HAJEK, 'Dobrý den, jsem Bára, AI asistentka pana Hájka.'],
    'firma = jméno, zastupovaný bez tvarů' => ['Jan Hájek', null, 'Dobrý den, jsem Bára, AI asistentka řemeslníka z firmy Jan Hájek.'],
    'firma jinak' => ['Jan Hájek podlahy', NamedMembers::HAJEK, 'Dobrý den, jsem Bára, AI asistentka pana Hájka z firmy Jan Hájek podlahy.'],
]);

it('řemeslník píše sám: zpráva odejde beze změny a první zpráva Báry potom nese oznámení s firmou', function () {
    $room = firstContactRoom($this->company);
    $own = firstContactOwn($this, $room, 'Zítra v osm jsem u vás. Jan Hájek');
    Outbound::dispatch('2026-11-03 10:02');
    $bara = firstContactAssistant($this, $room);
    Outbound::dispatch('2026-11-03 10:04');

    expect(Outbound::message($this->company, $own->id))->status->toBe(OutboundStatus::Sent)->ai_disclosure->toBeFalse()->body->toBe('Zítra v osm jsem u vás. Jan Hájek')
        ->and(Outbound::message($this->company, $bara->id))->body->toBe(FIRST_CONTACT_INTRODUCED);
});

it('karta: diktát řemeslníka odejde přesně, jak ho schválil; slova Báry dostanou oznámení s firmou', function (bool $dictated, string $body) {
    $card = firstContactCard($this, firstContactRoom($this->company), 'Ve čtvrtek v devět se zastavím.', $dictated);
    Outbound::dispatch('2026-11-03 10:02');

    expect(Outbound::message($this->company, $card->id))->status->toBe(OutboundStatus::Sent)->body->toBe($body);
})->with([
    'diktát řemeslníka' => [true, 'Ve čtvrtek v devět se zastavím.'],
    'slova Báry' => [false, 'Dobrý den, jsem Bára, AI asistentka pana Hájka z firmy Hájek podlahy. Ve čtvrtek v devět se zastavím.'],
]);

it('první SMS a pak první e-mail: oznámení s firmou nese první zpráva v každém kanálu', function () {
    $room = firstContactRoom($this->company);
    $sms = firstContactAssistant($this, $room, 'sms');
    Outbound::dispatch('2026-11-03 10:02');
    $email = firstContactAssistant($this, $room);
    Outbound::dispatch('2026-11-03 10:04');

    expect(Outbound::message($this->company, $sms->id))->channel->toBe('sms')->status->toBe(OutboundStatus::Sent)->body->toBe(FIRST_CONTACT_INTRODUCED)
        ->and(array_column(Outbound::sms(), 'text', 'phone'))->toBe(['+420731000111' => FIRST_CONTACT_INTRODUCED])
        ->and(Outbound::message($this->company, $email->id))->channel->toBe('email')->body->toBe(FIRST_CONTACT_INTRODUCED);
});

it('člověk, který už psal (týmž i jiným kanálem), dostane oznámení bez firmy', function (string $wrote) {
    $customer = Outbound::customer($this->company, $wrote);
    $bara = firstContactAssistant($this, $customer['room']);
    Outbound::dispatch('2026-11-03 10:02');

    expect(Outbound::message($this->company, $bara->id)->body)->toBe('Dobrý den, jsem Bára, AI asistentka pana Hájka. '.FIRST_CONTACT_HANDOFF);
})->with(['e-mailem' => 'email', 'SMS' => 'sms']);

it('první zpráva Báry se neodeslala: oznámení s firmou nese další', function () {
    $room = firstContactRoom($this->company);
    TestTransport::$send = 'failed';
    $failed = firstContactAssistant($this, $room);
    Outbound::dispatch('2026-11-03 10:02');
    TestTransport::$send = 'sent';
    $next = firstContactAssistant($this, $room);
    Outbound::dispatch('2026-11-03 10:04');

    expect(Outbound::message($this->company, $failed->id))->status->toBe(OutboundStatus::Failed)
        ->and(Outbound::message($this->company, $next->id))->status->toBe(OutboundStatus::Sent)->body->toBe(FIRST_CONTACT_INTRODUCED);
});

it('nový pokus zprávy, o které se nevědělo, jestli došla, nese oznámení jen jednou', function () {
    $unknown = firstContactAssistant($this, firstContactRoom($this->company));
    TestTransport::$send = 'timeout';
    Outbound::dispatch('2026-11-03 10:02');
    foreach (range(1, Dispatcher::LOOKUPS + 2) as $minute) {
        Outbound::dispatch(sprintf('2026-11-03 10:%02d', $minute + 2));
    }
    $asked = Outbound::proposals($this->company)[0];
    TestTransport::$send = 'sent';
    Outbound::at('2026-11-03 10:30');
    Proposals::answer($this->company, (string) $this->tradesman->id, $asked->id, ['decision' => 'approve']);
    $requeued = CompanyActions::run($this->company, new RequeueMessage($unknown->id, $asked->id));
    expect($requeued->ok())->toBeTrue((string) $requeued->reason);

    Outbound::dispatch('2026-11-03 10:33');

    expect(Outbound::message($this->company, $unknown->id))->attempt->toBe(2)->status->toBe(OutboundStatus::Sent)->body->toBe(FIRST_CONTACT_INTRODUCED);
});
