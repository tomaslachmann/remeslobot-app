<?php

use App\Domain\Actions\Actions;
use App\Domain\Actions\Actor;
use App\Domain\Actions\Ceiling\VerdictCeiling;
use App\Domain\Actions\Risk\Verdict;
use App\Domain\Ai\FakeModel;
use App\Domain\Ai\Reply;
use App\Domain\Assistant\Internal\TurnJournal;
use App\Domain\Assistant\Subjects\Room\RoomTurnSubject;
use App\Domain\Assistant\Tools\ReplyCustomer\Claims\Info\InfoClaim;
use App\Domain\Assistant\Tools\ReplyCustomer\Claims\Price\PriceClaim;
use App\Domain\Assistant\Tools\ReplyCustomer\ReplyCustomerTool;
use App\Domain\Assistant\Tools\ToolRun;
use App\Domain\Assistant\TurnFailed;
use App\Domain\Company\Actions\SetTradeAndRegion;
use App\Domain\Company\Company;
use App\Domain\Proposals\TurnKey;
use App\Domain\Rooms\Outbound\OutboundMessages;
use App\Domain\Rooms\Outbound\OutboundQueue;
use App\Domain\Rooms\RoomCustomer;
use App\Support\Tenancy\CompanyContext;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;
use Tests\Support\Actions\RunStatement;
use Tests\Support\Assistant\BlindFake\BlindFake;
use Tests\Support\Assistant\ReplyTurns;
use Tests\Support\Assistant\Turns;
use Tests\Support\CleanDatabase;
use Tests\Support\Companies;
use Tests\Support\CompanyActions;
use Tests\Support\PriceList;
use Tests\Support\Proposals;
use Tests\Support\Risk\GrantedAreas;

/*
 * Tvrzení `price` a krok brány podle scénáře přes šev tahu s fake modelem (#625). Zakladatel
 * 7. 11. 2026: „Nikdy, kritérium přepsat (Recommended)“ (cena mimo potvrzený ceník zákazníkovi
 * neodejde ani s povolením oblasti; povolení říká jen, jestli potvrzená cena odejde bez karty),
 * „Bez ceny a termínu sama (Recommended)“ a „Bez „za práci“ (Recommended)“. Bez povolení jde odpověď
 * s cenou na kartu a zákazník dostane jen šablonu bez ceny; kartu podrobně hlídá `ReplyCardTest` (#630).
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

/** Zákazník místnosti, pro kterého brána rozhoduje. */
function priceClaimCustomer(Company $company, string $room): ?string
{
    return CompanyContext::run($company->id, fn () => RoomCustomer::of($room));
}

/** @return list<string> texty zpráv řemeslníkovi (oznámení) */
function priceClaimNotices(Company $company): array
{
    return CompanyContext::run($company->id, fn () => DB::table('proposals')->where('type', 'notice')->orderBy('created_at')->get()
        ->map(fn (object $p) => (string) (json_decode($p->payload, true)['text'] ?? ''))->all());
}

/** Položka, o které model mluví: v tahu firmy `$company` je mimo scénář. */
function priceClaimOffScriptItem(Company $company, string $case): string
{
    return match ($case) {
        'unconfirmed' => PriceList::item($company),
        'foreign' => PriceList::confirmedItem(Companies::create('Jiná firma')),
        'free' => PriceList::confirmedItem($company, 'Doprava zdarma', 0),
        'made_up' => '0190a0a0-0000-7000-8000-000000000001',
        // Po změně plátcovství nesedí sazba (#525): firma se stala plátcem, položka sazbu nemá.
        'vat_mismatch' => tap(PriceList::confirmedItem($company), fn () => PriceList::vatPayer($company, true)),
        'retired' => tap(PriceList::confirmedItem($company), fn (string $id) => PriceList::retire($company, $id)),
        default => PriceList::confirmedItem($company),
    };
}

/** Tvrzení o ceně položky `$id`, s množstvím v jednotce položky, nebo bez něj. */
function priceClaim(string $id, int|float|null $quantity = null): array
{
    return ['kind' => 'price', 'price_item_id' => $id, 'quantity' => $quantity];
}

it('bez povolení oblasti jde odpověď s potvrzenou cenou na kartu a zákazník cenu nedostane', function () {
    $company = Companies::create('Hájek podlahy');
    $id = PriceList::confirmedItem($company);
    $room = ReplyTurns::room($company);
    GrantedAreas::install(false);
    $model = FakeModel::swap([ReplyTurns::call('Pokládka vyjde orientačně {claim:1}.', [priceClaim($id, 12)]), ReplyTurns::checkPasses(), Reply::withText('Tohle se už nezavolá.')]);

    Turns::run($company, $room);

    expect(Turns::steps($company))->toContain('gate_decision:propose')
        ->and($model->remaining())->toBe(1)
        ->and(ReplyTurns::checkCalls($model))->toHaveCount(1)
        ->and(array_column(Turns::outbound($company, $room), 'body'))->toBe([ReplyTurns::PENDING_TEXT])
        ->and(GrantedAreas::$asked)->toContain(PriceClaim::class)
        ->and(GrantedAreas::$scopes)->each->toBe(priceClaimCustomer($company, $room))
        ->and(priceClaimNotices($company))->toBe([]);
});

it('povolení pro jiného zákazníka nebo jiný typ cenu bez karty nepustí', function (bool $otherCustomer) {
    $company = Companies::create('Hájek podlahy');
    $id = PriceList::confirmedItem($company);
    $room = ReplyTurns::room($company);
    GrantedAreas::install(true, onlyFor: $otherCustomer ? '0190a0a0-0000-7000-8000-000000000000' : null, onlyType: $otherCustomer ? null : InfoClaim::class);
    FakeModel::swap([ReplyTurns::call('Pokládka vyjde orientačně {claim:1}.', [priceClaim($id, 12)]), ReplyTurns::checkPasses()]);

    Turns::run($company, $room);

    expect(Turns::steps($company))->toContain('gate_decision:propose')
        ->and(array_column(Turns::outbound($company, $room), 'body'))->toBe([ReplyTurns::PENDING_TEXT])
        ->and(priceClaimNotices($company))->toBe([]);
})->with(['jiný zákazník' => true, 'jiný typ' => false]);

it('s povolením oblasti odejde potvrzená cena sama a řemeslník dostane zprávu', function (int|float|null $quantity, string $draft, string $phrase) {
    $company = Companies::create('Hájek podlahy');
    $id = PriceList::confirmedItem($company);
    $room = ReplyTurns::room($company);
    GrantedAreas::install(true, onlyFor: priceClaimCustomer($company, $room), onlyType: PriceClaim::class);
    $model = FakeModel::swap([ReplyTurns::call($draft, [priceClaim($id, $quantity)]), ReplyTurns::checkPasses()]);

    Turns::run($company, $room);
    $sent = str_replace('{claim:1}', $phrase, $draft);

    expect(Turns::steps($company))->toContain('gate_decision:execute_and_notify')
        ->and(ReplyTurns::checkedClaims(ReplyTurns::checkCalls($model)[0])[0])->toMatchArray(['kind' => 'price', 'id' => $id, 'phrase' => $phrase])
        ->and(array_column(Turns::outbound($company, $room), 'body'))->toBe([$sent])
        ->and(priceClaimNotices($company))->toBe(["Zákazníkovi jsem rovnou odpověděla: „{$sent}“"])
        ->and(Turns::all($company)[0]->state)->toBe('done')
        ->and(Turns::handoffs($company))->toBe([]);
})->with([
    'plocha 12 m², bez „za práci“' => [12, 'Pokládka vyjde orientačně {claim:1}.', '4–5 tisíc'],
    'desetinná plocha' => [12.5, 'Pokládka vyjde orientačně {claim:1}.', '4–5 tisíc'],
    'bez množství sazba' => [null, 'Pokládka je {claim:1}.', 'od 350 Kč/m²'],
]);

it('plátce DPH uslyší základ ceny ze sazby i z rozpětí, neplátce DPH ne; kontrola dostane týž tvar', function (bool $payer, string $basis, int|float|null $quantity, string $phrase, string $rate) {
    $company = Companies::create('Hájek podlahy');
    PriceList::run($company, new RunStatement('update companies set vat_payer = ?, price_basis = ? where id = ?', [$payer ? 'true' : 'false', $basis, $company->id]));
    $id = CompanyActions::string(PriceList::add($company, vatCode: $payer ? 'standard' : null)->data['item_id'] ?? null, 'Položka nevznikla.');
    PriceList::confirm($company, $id);
    $room = ReplyTurns::room($company);
    GrantedAreas::install(true, onlyFor: priceClaimCustomer($company, $room), onlyType: PriceClaim::class);
    $model = FakeModel::swap([ReplyTurns::call('Pokládka vyjde {claim:1}.', [priceClaim($id, $quantity)]), ReplyTurns::checkPasses()]);

    Turns::run($company, $room);
    $checked = ReplyTurns::checkedClaims(ReplyTurns::checkCalls($model)[0])[0];

    expect(array_column(Turns::outbound($company, $room), 'body'))->toBe(["Pokládka vyjde {$phrase}."])
        ->and($checked)->toMatchArray(['kind' => 'price', 'id' => $id, 'phrase' => $phrase, 'rate' => $rate]);
})->with([
    'plátce, ceny s DPH, sazba' => [true, 'gross', null, 'od 350 Kč/m² s DPH', 'od 350 Kč/m² s DPH'],
    'plátce, ceny s DPH, rozpětí' => [true, 'gross', 12, '4–5 tisíc s DPH', 'od 350 Kč/m² s DPH'],
    'plátce, ceny bez DPH, sazba' => [true, 'net', null, 'od 350 Kč/m² bez DPH', 'od 350 Kč/m² bez DPH'],
    'plátce, ceny bez DPH, rozpětí' => [true, 'net', 12, '4–5 tisíc bez DPH', 'od 350 Kč/m² bez DPH'],
    'neplátce, sazba' => [false, 'net', null, 'od 350 Kč/m²', 'od 350 Kč/m²'],
]);

it('cena mimo scénář neodejde ani s povolením: tah hned skončí šablonou předání a otázkou řemeslníkovi', function (string $case, int|float|null $quantity) {
    $company = Companies::create('Hájek podlahy');
    $id = priceClaimOffScriptItem($company, $case);
    if (in_array($case, ['unconfirmed', 'foreign', 'made_up', 'vat_mismatch', 'retired'], true)) {
        BlindFake::knows($id, 'test chyby: položka mimo potvrzený ceník (nepotvrzená, jiné firmy, vymyšlená, s nesedící sazbou, vyřazená) v promptu není; fake ji posílá schválně');
    }
    $room = ReplyTurns::room($company);
    GrantedAreas::install(true);
    $model = FakeModel::swap([ReplyTurns::call('Pokládka vyjde orientačně {claim:1}.', [priceClaim($id, $quantity)]), Reply::withText('Tohle se už nezavolá.')]);

    Turns::run($company, $room);
    $turn = Turns::all($company)[0];

    expect($model->remaining())->toBe(1)
        ->and(ReplyTurns::checkCalls($model))->toBe([])
        ->and(Turns::steps($company))->toContain('gate_decision:execute')
        ->and(array_column(Turns::outbound($company, $room), 'body'))->toBe([ReplyTurns::HANDOFF_TEXT])
        ->and(Turns::handoffs($company))->toEqual([Turns::handoff($turn, 'no_customer_reply', true)])
        ->and(priceClaimNotices($company))->toBe([]);
})->with([
    'nepotvrzená položka' => ['unconfirmed', 12],
    'položka jiné firmy' => ['foreign', 12],
    'vymyšlené id' => ['made_up', null],
    'položka s nesedící sazbou po změně plátcovství (#525)' => ['vat_mismatch', 12],
    'vyřazená položka (#525)' => ['retired', 12],
    'položka za 0 Kč' => ['free', null],
    'množství, ze kterého částka nevyjde' => ['confirmed', 0],
    'záporné množství' => ['confirmed', -3],
]);

it('izolace firem: potvrzená položka firmy A v tahu firmy B zákazníkovi B neodejde', function () {
    $a = Companies::create('Hájek podlahy');
    $foreign = PriceList::confirmedItem($a);
    BlindFake::knows($foreign, 'test izolace: položka firmy A, kterou tah firmy B nemá odkud znát; fake ji posílá schválně');
    $b = Companies::create('Malíři');
    PriceList::confirmedItem($b, 'Malování', 9000);
    $room = ReplyTurns::room($b);
    GrantedAreas::install(true);
    FakeModel::swap([ReplyTurns::call('Pokládka vyjde orientačně {claim:1}.', [priceClaim($foreign, 12)])]);

    Turns::run($b, $room);

    expect(array_column(Turns::outbound($b, $room), 'body'))->toBe([ReplyTurns::HANDOFF_TEXT])
        ->and(Turns::outbound($a, $room))->toBe([]);
});

it('jiné tvrzení bez opory vedle ceny nechá dnešní další pokus a brána se na cenu neptá', function () {
    $company = Companies::create('Hájek podlahy');
    $id = PriceList::confirmedItem($company);
    $room = ReplyTurns::room($company);
    GrantedAreas::install(false);
    $model = FakeModel::swap([
        ReplyTurns::call('Pokládka vyjde orientačně {claim:2}.', [['kind' => 'info', 'topic_id' => 'neexistuje'], priceClaim($id, 12)]),
        ReplyTurns::call('Kde se bude pracovat?', [], 'call_second'),
        ReplyTurns::checkPasses(),
    ]);

    Turns::run($company, $room);

    expect(ReplyTurns::results($model)[0][0])->toStartWith('Tvrzení 1 nemá oporu, nic neodešlo.')
        ->and(ReplyTurns::results($model)[0][1])->toBeTrue()
        ->and(GrantedAreas::$asked)->not->toContain(PriceClaim::class)
        ->and(array_column(Turns::outbound($company, $room), 'body'))->toBe(['Kde se bude pracovat?']);
});

it('odpověď bez ceny odejde sama a brána se na povolení ceny neptá', function () {
    $company = Companies::create('Hájek podlahy');
    $room = ReplyTurns::room($company);
    GrantedAreas::install(false);
    FakeModel::swap([ReplyTurns::call('Kde se bude pracovat?', [['kind' => 'info', 'topic_id' => 'company_profile']]), ReplyTurns::checkPasses()]);

    Turns::run($company, $room);

    expect(Turns::steps($company))->toContain('gate_decision:execute')
        ->and(GrantedAreas::$asked)->not->toContain(PriceClaim::class)
        ->and(array_column(Turns::outbound($company, $room), 'body'))->toBe(['Kde se bude pracovat?']);
});

it('nástroj nabízí tvrzení price s položkou a množstvím, popis už cenu neodmítá', function () {
    $definition = app(ReplyCustomerTool::class)->definition();
    $schema = json_decode($definition->parametersSchema, true, flags: JSON_THROW_ON_ERROR);
    $price = array_values(array_filter($schema['properties']['claims']['items']['anyOf'], fn (array $kind) => $kind['properties']['kind']['enum'] === ['price']));

    expect($price)->toHaveCount(1)
        ->and($price[0]['required'])->toBe(['kind', 'price_item_id', 'quantity'])
        ->and($price[0]['additionalProperties'])->toBeFalse()
        ->and($price[0]['properties']['quantity']['type'])->toBe(['number', 'null'])
        ->and($definition->description)->toContain('tvrzením price')->not->toContain('Cenu ani termín');
});

it('obnova tahu s povolenou cenou po odeslání: tah skončí hotový, druhá zpráva ani druhé oznámení nevznikne', function () {
    $company = Companies::create('Hájek podlahy');
    $id = PriceList::confirmedItem($company);
    $room = ReplyTurns::room($company);
    GrantedAreas::install(true, onlyType: PriceClaim::class);
    $model = FakeModel::swap([ReplyTurns::call('Pokládka vyjde orientačně {claim:1}.', [priceClaim($id, 12)]), ReplyTurns::checkPasses()]);
    Turns::breakInserts('assistant_turn_steps', 'tool_result');

    expect(fn () => Turns::run($company, $room))->toThrow(TurnFailed::class);
    Turns::repairInserts();
    Turns::run($company, $room);

    expect(array_column(Turns::outbound($company, $room), 'body'))->toBe(['Pokládka vyjde orientačně 4–5 tisíc.'])
        ->and(priceClaimNotices($company))->toBe(['Zákazníkovi jsem rovnou odpověděla: „Pokládka vyjde orientačně 4–5 tisíc.“'])
        ->and(ReplyTurns::checkCalls($model))->toHaveCount(1)
        ->and(Turns::all($company)[0]->state)->toBe('done')
        ->and(Turns::handoffs($company))->toBe([]);
});

it('cena, která dostala oporu až po rozhodnutí brány, neodejde nad strop verdiktu z brány', function (?VerdictCeiling $ceiling) {
    $company = Companies::create('Hájek podlahy');
    $id = PriceList::confirmedItem($company);
    $room = ReplyTurns::room($company);
    GrantedAreas::install(false);
    $model = FakeModel::swap([Reply::withToolCall('lookup', [], id: 'call_lookup')]);
    Turns::breakInserts('assistant_turn_steps', 'tool_result');
    expect(fn () => Turns::run($company, $room))->toThrow(TurnFailed::class);
    Turns::repairInserts();
    $turn = app(TurnJournal::class)->running($company->id, RoomTurnSubject::NAME, $room);
    $actor = Actor::assistant($company->id);
    $call = ReplyTurns::call('Pokládka vyjde orientačně {claim:1}.', [priceClaim($id, 12)])->toolCalls()[0];

    $outcome = app(ReplyCustomerTool::class)->run($call, new ToolRun($turn, TurnKey::call($turn->id, 99, 0), $ceiling === null ? $actor : $actor->under($ceiling)));

    expect($outcome->isError)->toBeTrue()
        ->and($outcome->handover->reply)->toBeNull()
        ->and(ReplyTurns::checkCalls($model))->toBe([])
        ->and(Turns::outbound($company, $room))->toBe([]);
})->with([
    'brána pustila bez názoru' => [fn () => VerdictCeiling::gate(Verdict::Execute, null, false)],
    'bez stropu' => [null],
]);

it('bez povolení rozhodne nejpřísnější tvrzení: cena vedle volného tvrzení jde na návrh v obou pořadích', function (array $free, bool $priceFirst) {
    $company = Companies::create('Hájek podlahy');
    $owner = Companies::user();
    Companies::addMember($company, $owner);
    $version = CompanyContext::run($company->id, fn () => Company::current()->version);
    expect(app(Actions::class)->run(Actor::tradesman($company->id, $owner->id), new SetTradeAndRegion('podlahy', 'Praha', $version))->ok())->toBeTrue();
    $id = PriceList::confirmedItem($company);
    $room = ReplyTurns::room($company);
    GrantedAreas::install(false);
    $claims = $priceFirst ? [priceClaim($id, 12), $free] : [$free, priceClaim($id, 12)];
    $place = $priceFirst ? 1 : 2;
    FakeModel::swap([ReplyTurns::call("Podlahy děláme, pokládka vyjde orientačně {claim:{$place}}.", $claims), ReplyTurns::checkPasses()]);

    Turns::run($company, $room);

    expect(Turns::steps($company))->toContain('gate_decision:propose')->not->toContain('gate_decision:execute')
        ->and(array_column(Turns::outbound($company, $room), 'body'))->toBe([ReplyTurns::PENDING_TEXT]);
})->with([
    'info' => [['kind' => 'info', 'topic_id' => 'company_profile']],
    'public_profile' => [['kind' => 'public_profile', 'field' => 'trade']],
])->with(['cena první' => true, 'cena druhá' => false]);
