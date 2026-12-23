<?php

use App\Domain\Ai\FakeModel;
use App\Domain\Assistant\ClaimChecks\ClaimCheck;
use App\Domain\Assistant\Script\Script;
use App\Domain\Assistant\Tools\ReplyCustomer\Claims\Handoff\HandoffClaim;
use App\Domain\Assistant\Tools\ReplyCustomer\Claims\Price\PriceClaim;
use App\Domain\Assistant\Tools\ReplyCustomer\ReplyCustomerTool;
use App\Domain\Assistant\TurnFailed;
use App\Domain\Company\Company;
use App\Domain\Proposals\TurnKey;
use App\Domain\Rooms\Outbound\OutboundMessages;
use App\Domain\Rooms\Outbound\OutboundQueue;
use App\Models\User;
use App\Support\Tenancy\CompanyContext;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;
use Tests\Support\Assistant\ReplyTurns;
use Tests\Support\Assistant\Turns;
use Tests\Support\CleanDatabase;
use Tests\Support\Companies;
use Tests\Support\PriceList;
use Tests\Support\Proposals;
use Tests\Support\Risk\GrantedAreas;
use Tests\Support\Users\NamedMembers;

/*
 * Fráze tvrzení `handoff`, kterou kód vloží do odpovědi zákazníkovi, mluví za zastupovaného člena
 * (#1061, review PR #1078 B1: „na slevu se zeptám pana Hájka“). Tvar je z pádů účtu, bez nich zůstává
 * dosavadní „řemeslník“. Vedle ceny, která by šla na kartu, jde jen otázka (jedna karta na zprávu, #1990). Kontrola odpovědi dostane, za koho Bára mluví. Šablona pod klíčem, pod kterým
 * už zpráva je, se po pádu nepošle znovu, i když by ji tvary jména složily jinak (review PR #1078 L2).
 */

uses(CleanDatabase::class);

beforeEach(function () {
    Proposals::registerTestModules();
    Turns::registerTestModules();
    PriceList::acceptSignatures();
    app()->bind(OutboundMessages::class, OutboundQueue::class);
    Queue::fake();
});

afterEach(fn () => Turns::repairInserts());

const PRINCIPAL_DISCOUNT_REPLY = 'Vyjde to orientačně 4–5 tisíc, na slevu se zeptám pana Hájka.';

/** @return array{Company, string, User} firma s panem Hájkem, místnost se zákazníkem a vlastník */
function principalHandoffRoom(): array
{
    $company = Companies::create('Hájek podlahy');
    $owner = NamedMembers::add($company, 'Petr Hájek', 'male', NamedMembers::HAJEK);

    return [$company, ReplyTurns::room($company), $owner];
}

/** Odpověď s cenou a předáním slevy; s `$granted` cena odejde rovnou, bez ní by šla na kartu (#1990: jen otázka). */
function principalDiscountReply(Company $company, string $room, bool $granted): void
{
    $price = ['kind' => 'price', 'price_item_id' => PriceList::confirmedItem($company), 'quantity' => 12];
    GrantedAreas::install($granted, onlyType: $granted ? PriceClaim::class : null);
    FakeModel::swap([
        ReplyTurns::call('Vyjde to orientačně {claim:1}, {claim:2}.', [$price, ['kind' => 'handoff', 'topic_kind' => 'discount', 'requested_discount_bp' => 2000, 'quote_id' => null]]),
        ReplyTurns::checkPasses(),
    ]);
    Turns::run($company, $room);
}

it('fráze předání mluví za zastupovaného v pádě fráze, bez tvarů jako dosud', function (?string $gender, ?array $forms, array $phrases) {
    $company = Companies::create('Hájek podlahy');
    NamedMembers::add($company, $gender === 'female' ? 'Jana Hájková' : 'Petr Hájek', $gender, $forms);
    $script = app(Script::class)->for($company->id, null, 'sms', CarbonImmutable::now());
    $phrase = fn (string $topic) => CompanyContext::run($company->id, fn () => app(HandoffClaim::class)->phrase(['kind' => 'handoff', 'topic_kind' => $topic, 'requested_discount_bp' => null, 'quote_id' => null], $script));

    expect(array_map($phrase, ['discount', 'complaint', 'work_date', 'other']))->toBe($phrases);
})->with([
    'pan Hájek' => ['male', NamedMembers::HAJEK, ['na slevu se zeptám pana Hájka', 'reklamaci předám panu Hájkovi', 'na termín práce se zeptám pana Hájka', 'na to se zeptám pana Hájka']],
    'paní Hájková' => ['female', NamedMembers::HAJKOVA, ['na slevu se zeptám paní Hájkové', 'reklamaci předám paní Hájkové', 'na termín práce se zeptám paní Hájkové', 'na to se zeptám paní Hájkové']],
    'bez tvarů' => ['male', null, ['na slevu se zeptám řemeslníka', 'reklamaci předám řemeslníkovi', 'na termín práce se zeptám řemeslníka', 'na to se zeptám řemeslníka']],
]);

it('popis tvrzení handoff ukazuje přesně to, co {claim:n} doplní, ať text kolem věc ani jméno neopakuje (#1180)', function () {
    [$company] = principalHandoffRoom();
    $script = app(Script::class)->for($company->id, null, 'sms', CarbonImmutable::now());
    $phrases = array_map(fn (string $topic) => CompanyContext::run($company->id, fn () => app(HandoffClaim::class)->phrase(['kind' => 'handoff', 'topic_kind' => $topic, 'requested_discount_bp' => null, 'quote_id' => null], $script)), ['discount', 'complaint', 'work_date', 'other']);
    $schema = json_decode(app(ReplyCustomerTool::class)->definition()->parametersSchema, true, flags: JSON_THROW_ON_ERROR);
    $handoff = array_values(array_filter($schema['properties']['claims']['items']['anyOf'], fn (array $item) => $item['properties']['kind']['enum'] === [HandoffClaim::NAME]))[0];

    $expected = [...array_map(fn (?string $phrase) => '„'.$phrase.'“', $phrases), 'Věc ani jméno kolem {claim:n} nepiš, třeba „Vyjde to orientačně {claim:1}, {claim:2}.“'];

    expect($phrases)->toBe(['na slevu se zeptám pana Hájka', 'reklamaci předám panu Hájkovi', 'na termín práce se zeptám pana Hájka', 'na to se zeptám pana Hájka'])
        ->and($handoff['properties']['topic_kind']['description'])->toContain(...$expected);
});

it('cena s povolením a sleva: zákazník rovnou dostane „zeptám se pana Hájka“', function () {
    [$company, $room] = principalHandoffRoom();

    principalDiscountReply($company, $room, granted: true);

    expect(array_column(Turns::outbound($company, $room), 'body'))->toBe([PRINCIPAL_DISCOUNT_REPLY]);
});

// Zakladatel 13. 12. 2026: „Jedna karta na zprávu (Doporučeno)“ (#1990): karta s frází za pana Hájka nevznikne, takže
// ani není co mezi kartou a schválením přeskládat; řemeslník dostane jen otázku a zákazník šablonu předání.
it('cena bez povolení a sleva: karta s frází za pana Hájka nevznikne, jen otázka a šablona předání', function () {
    [$company, $room] = principalHandoffRoom();

    principalDiscountReply($company, $room, granted: false);

    expect(CompanyContext::run($company->id, fn () => DB::table('proposals')->where('type', 'approval')->count()))->toBe(0)
        ->and(Turns::handoffs($company))->toHaveCount(1)
        ->and(array_column(Turns::outbound($company, $room), 'body'))->toBe(['Tohle vám řekne pan Hájek sám, napíšu mu to.']);
});

it('kontrola odpovědi dostane, za koho Bára mluví, ve všech pádech', function () {
    [$company, $room] = principalHandoffRoom();
    $model = FakeModel::swap([ReplyTurns::call('Kde se bude pracovat?', [['kind' => 'info', 'topic_id' => 'company_profile']]), ReplyTurns::checkPasses()]);

    Turns::run($company, $room);

    expect(ReplyTurns::checkInput(ReplyTurns::checkCalls($model)[0])['facts'])->toContain([
        'kind' => ClaimCheck::SPEAKS_FOR,
        'content' => ['role' => 'řemeslník', 'name' => 'pan Hájek', 'genitive' => 'pana Hájka', 'dative' => 'panu Hájkovi', 'accusative' => 'pana Hájka', 'instrumental' => 'panem Hájkem'],
    ]);
});

it('tvary jména se doplní mezi pádem a novým pokusem: odejde jedna šablona a tah doběhne', function () {
    $company = Companies::create('Hájek podlahy');
    $owner = NamedMembers::add($company, 'Petr Hájek', 'male', null);
    $room = ReplyTurns::room($company);
    FakeModel::swap([ReplyTurns::call('Zeptám se.', [['kind' => 'handoff', 'topic_kind' => 'discount', 'requested_discount_bp' => 2000, 'quote_id' => null]])]);
    Turns::breakInserts('assistant_turn_steps', 'tool_result');

    expect(fn () => Turns::run($company, $room))->toThrow(TurnFailed::class);
    NamedMembers::correct($owner, NamedMembers::HAJEK);
    Turns::repairInserts();
    Turns::run($company, $room);
    $turn = Turns::all($company)[0];
    $keys = CompanyContext::run($company->id, fn () => DB::table('room_messages')->where('room_id', $room)->where('direction', 'outbound')->pluck('idempotency_key')->all());

    expect(array_column(Turns::outbound($company, $room), 'body'))->toBe([ReplyTurns::HANDOFF_TEXT])
        ->and($keys)->toBe([TurnKey::template(TurnKey::call($turn->id, 1, 0))])
        ->and($turn->state)->toBe('done');
});
