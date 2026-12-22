<?php

use App\Domain\Actions\Outcome;
use App\Domain\Events\EventConsumers;
use App\Domain\PriceList\PriceListItem;
use App\Domain\PriceList\PriceListItemOrigin;
use App\Domain\Proposals\Commands\ChangePriceListItemPrice\ChangePriceListItemPriceCommand;
use App\Domain\Proposals\DeviceSignature;
use App\Domain\Proposals\Proposal;
use App\Domain\Proposals\ProposalSignature;
use App\Domain\Proposals\SettlementOutcome;
use App\Support\Tenancy\CompanyContext;
use Illuminate\Support\Str;
use Tests\Support\CleanDatabase;
use Tests\Support\Companies;
use Tests\Support\CompanyActions;
use Tests\Support\PriceList;
use Tests\Support\Proposals;
use Tests\Support\Proposals\AcceptSignatures;

/*
 * „Změň ceník“ je návrh, který řemeslník potvrdí (#107): řečená cena se tiše nepřepisuje. Cena se
 * změní až po souhlasu s podpisem; exekutor je konzument logu, proto se skutečným commitem.
 */

uses(CleanDatabase::class);

beforeEach(function () {
    Proposals::registerTestModules();
    PriceList::acceptSignatures();
});

/** @return array{type: string, input: array<string, mixed>} */
function changePriceCommand(string $itemId, int $version = 2, int $price = 38000): array
{
    return ['type' => 'change_price_list_item_price', 'input' => ['item_id' => $itemId, 'expected_version' => $version, 'unit_price' => $price, 'origin' => PriceListItemOrigin::Dictation->value]];
}

it('člen firmy schválí návrh: návrh ceník nezmění, souhlas s podpisem ano a podpis se ověřuje nad souhlasem', function (string $role) {
    [$a] = Companies::two();
    $id = PriceList::confirmedItem($a);
    $room = Proposals::room($a);
    $user = Companies::user();
    Companies::addMember($a, $user, $role);
    AcceptSignatures::$messages = [];

    $approval = Proposals::approval($a, $room, changePriceCommand($id), text: null);
    $proposal = Proposals::load($a, $approval);

    expect($proposal->requires_signature)->toBeTrue()
        ->and(PriceList::load($a, $id)->unit_price)->toBe(35000);

    Proposals::answer($a, $user->id, $approval, ['decision' => 'approve'], new DeviceSignature($proposal->payload_hash, PriceList::SIGNED));
    app(EventConsumers::class)->run();
    $message = ProposalSignature::message($a->id, $approval, $proposal->payload_hash, ['decision' => 'approve']);

    expect(PriceList::load($a, $id))->unit_price->toBe(38000)->origin->toBe(PriceListItemOrigin::Dictation)->version->toBe(3)
        ->and(Proposals::load($a, $approval)->outcome)->toBe(SettlementOutcome::Approved)
        ->and(AcceptSignatures::$messages)->toBe([$message, $message])
        ->and(CompanyActions::events($a, 'price_list_item.price_changed')[0]['payload'])
        ->toEqual(['unit_price' => 38000, 'previous_unit_price' => 35000, 'origin' => 'dictation', 'previous_origin' => 'dictation']);
})->with(['owner', 'member']);

it('uživatel mimo firmu cenu přes návrh nezmění', function () {
    [$a, $b] = Companies::two();
    $id = PriceList::confirmedItem($a);
    $approval = Proposals::approval($a, Proposals::room($a), changePriceCommand($id), text: null);
    $hash = Proposals::load($a, $approval)->payload_hash;

    Proposals::answer($a, PriceList::member($b), $approval, ['decision' => 'approve'], new DeviceSignature($hash, PriceList::SIGNED));
    app(EventConsumers::class)->run();

    expect(PriceList::load($a, $id)->unit_price)->toBe(35000)
        ->and(Proposals::load($a, $approval)->outcome)->toBe(SettlementOutcome::Failed);
});

it('souhlas bez podpisu cenu nezmění', function () {
    [$a] = Companies::two();
    $id = PriceList::confirmedItem($a);
    $approval = Proposals::approval($a, Proposals::room($a), changePriceCommand($id), text: null);

    $result = Proposals::answer($a, PriceList::member($a), $approval, ['decision' => 'approve']);
    app(EventConsumers::class)->run();

    expect($result->ok())->toBeFalse()
        ->and(PriceList::load($a, $id)->unit_price)->toBe(35000);
});

it('odmítnutý návrh cenu nezmění', function () {
    [$a] = Companies::two();
    $id = PriceList::confirmedItem($a);
    $approval = Proposals::approval($a, Proposals::room($a), changePriceCommand($id), text: null);

    Proposals::answer($a, PriceList::member($a), $approval, ['decision' => 'decline']);
    app(EventConsumers::class)->run();

    expect(PriceList::load($a, $id)->unit_price)->toBe(35000)
        ->and(Proposals::load($a, $approval)->outcome)->toBe(SettlementOutcome::Declined);
});

it('když se položka mezitím změnila, starý souhlas ji nepřepíše a návrh skončí failed', function () {
    [$a] = Companies::two();
    $id = PriceList::confirmedItem($a);
    $approval = Proposals::approval($a, Proposals::room($a), changePriceCommand($id), text: null);
    PriceList::changePrice($a, $id, 40000);
    $hash = Proposals::load($a, $approval)->payload_hash;

    Proposals::answer($a, PriceList::member($a), $approval, ['decision' => 'approve'], new DeviceSignature($hash, PriceList::SIGNED));
    app(EventConsumers::class)->run();

    expect(PriceList::load($a, $id)->unit_price)->toBe(40000)
        ->and(Proposals::load($a, $approval)->outcome)->toBe(SettlementOutcome::Failed);
});

it('neproveditelný návrh nevznikne', function (Closure $input, string $code) {
    [$a, $b] = Companies::two();
    $id = PriceList::confirmedItem($a);
    $foreign = PriceList::confirmedItem($b);
    $command = changePriceCommand($id);
    $command['input'] = $input($command['input'], $foreign);

    $result = Proposals::raise($a, 'approval', ['command' => $command], Proposals::room($a));

    expect($result->outcome)->toBe(Outcome::Rejected)
        ->and($result->data['code'])->toBe($code);
})->with([
    'pole navíc' => [fn (array $input) => [...$input, 'amount' => 1], 'invalid_payload'],
    'chybí verze' => [fn (array $input) => array_diff_key($input, ['expected_version' => 1]), 'invalid_payload'],
    'záporná cena' => [fn (array $input) => [...$input, 'unit_price' => -1], 'invalid_payload'],
    'cena textem' => [fn (array $input) => [...$input, 'unit_price' => '380'], 'invalid_payload'],
    'neznámý původ' => [fn (array $input) => [...$input, 'origin' => 'unknown'], 'invalid_payload'],
    'položka není UUID' => [fn (array $input) => [...$input, 'item_id' => 'x'], 'invalid_payload'],
    'položka neexistuje' => [fn (array $input) => [...$input, 'item_id' => (string) Str::uuid7()], 'invalid_payload'],
    'položka cizí firmy' => [fn (array $input, string $foreign) => [...$input, 'item_id' => $foreign], 'invalid_payload'],
    'jiná verze než položka' => [fn (array $input) => [...$input, 'expected_version' => 1], 'stale_version'],
    'stejná cena jako položka' => [fn (array $input) => [...$input, 'unit_price' => 35000], 'price_unchanged'],
    'cena nad 2^53 − 1' => [fn (array $input) => [...$input, 'unit_price' => PriceListItem::MAX_PRICE + 1], 'invalid_price'],
]);

it('návrh na nulovou cenu vznikne', function () {
    [$a] = Companies::two();
    $id = PriceList::confirmedItem($a);

    $result = Proposals::raise($a, 'approval', ['command' => changePriceCommand($id, price: 0)], Proposals::room($a));

    expect($result->ok())->toBeTrue();
});

it('text karty skládá příkaz ze vstupu: haléře na koruny, celé tisíce i haléře', function (int $price, string $text) {
    [$a] = Companies::two();
    $id = PriceList::confirmedItem($a);
    $command = changePriceCommand($id, price: $price);

    expect(CompanyContext::run($a->id, fn () => app(ChangePriceListItemPriceCommand::class)->text($command['input'])))->toBe($text)
        ->and(Proposals::raise($a, 'approval', ['text' => $text, 'command' => $command], Proposals::room($a))->ok())->toBeTrue();
})->with([
    'koruny' => [38000, 'Změnit v ceníku „Pokládka vinylu“ z 350 Kč na 380 Kč za m²?'],
    'review #520: 3 800 000 haléřů' => [3800000, 'Změnit v ceníku „Pokládka vinylu“ z 350 Kč na 38 000 Kč za m²?'],
    's haléři' => [38050, 'Změnit v ceníku „Pokládka vinylu“ z 350 Kč na 380,50 Kč za m²?'],
]);

it('schválení s textem, který neodpovídá vstupu, nevznikne', function (string $text) {
    [$a] = Companies::two();
    $id = PriceList::confirmedItem($a);

    $result = Proposals::raise($a, 'approval', ['text' => $text, 'command' => changePriceCommand($id, price: 3800000)], Proposals::room($a));

    expect($result->outcome)->toBe(Outcome::Rejected)
        ->and($result->data['code'])->toBe('invalid_payload')
        ->and(CompanyContext::run($a->id, fn () => Proposal::query()->count()))->toBe(0);
})->with([
    'jiná částka (review #520)' => ['Změnit vinyl na 380 Kč?'],
    'text navíc' => ['Změnit v ceníku „Pokládka vinylu“ z 350 Kč na 38 000 Kč za m²? Hned.'],
]);

it('schválení bez textu dostane text karty složený ze vstupu', function () {
    [$a] = Companies::two();
    $id = PriceList::confirmedItem($a);

    $proposal = Proposals::load($a, Proposals::approval($a, Proposals::room($a), changePriceCommand($id, price: 3800000), text: null));

    expect($proposal->payload['text'] ?? null)->toBe('Změnit v ceníku „Pokládka vinylu“ z 350 Kč na 38 000 Kč za m²?');
});
