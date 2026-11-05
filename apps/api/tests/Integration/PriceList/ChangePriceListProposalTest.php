<?php

use App\Domain\Events\EventConsumers;
use App\Domain\PriceList\PriceListItemOrigin;
use App\Domain\Proposals\DeviceSignature;
use App\Domain\Proposals\ProposalSignature;
use App\Domain\Proposals\SettlementOutcome;
use Illuminate\Support\Str;
use Tests\Support\CistaDatabaze;
use Tests\Support\CompanyActions;
use Tests\Support\Firmy;
use Tests\Support\PriceList;
use Tests\Support\Proposals;
use Tests\Support\Proposals\AcceptSignatures;

/*
 * „Změň ceník“ je návrh, který řemeslník potvrdí (#107): řečená cena se tiše nepřepisuje. Cena se
 * změní až po souhlasu s podpisem; exekutor je konzument logu, proto se skutečným commitem.
 */

uses(CistaDatabaze::class);

beforeEach(function () {
    Proposals::registerTestModules();
    PriceList::acceptSignatures();
});

/** @return array{type: string, input: array<string, mixed>} */
function changePriceCommand(string $itemId, int $version = 2, int $price = 38000): array
{
    return ['type' => 'change_price_list_item_price', 'input' => ['item_id' => $itemId, 'expected_version' => $version, 'unit_price' => $price, 'origin' => PriceListItemOrigin::Dictation->value]];
}

it('návrh ceník nezmění, souhlas s podpisem ano a podpis se ověřuje nad souhlasem', function () {
    [$a] = Firmy::dve();
    $id = PriceList::confirmedItem($a);
    $room = Proposals::room($a);
    $user = Proposals::tradesman($a);
    AcceptSignatures::$messages = [];

    $approval = Proposals::approval($a, $room, changePriceCommand($id));
    $proposal = Proposals::load($a, $approval);

    expect($proposal->requires_signature)->toBeTrue()
        ->and(PriceList::load($a, $id)->unit_price)->toBe(35000);

    Proposals::answer($a, $user, $approval, ['decision' => 'approve'], new DeviceSignature($proposal->payload_hash, PriceList::SIGNED));
    app(EventConsumers::class)->run();
    $message = ProposalSignature::message($a->id, $approval, $proposal->payload_hash, ['decision' => 'approve']);

    expect(PriceList::load($a, $id))->unit_price->toBe(38000)->origin->toBe(PriceListItemOrigin::Dictation)->version->toBe(3)
        ->and(Proposals::load($a, $approval)->outcome)->toBe(SettlementOutcome::Approved)
        ->and(AcceptSignatures::$messages)->toBe([$message, $message])
        ->and(CompanyActions::events($a, 'price_list_item.price_changed')[0]['payload'])
        ->toEqual(['unit_price' => 38000, 'previous_unit_price' => 35000, 'origin' => 'dictation', 'previous_origin' => 'dictation']);
});

it('souhlas bez podpisu cenu nezmění', function () {
    [$a] = Firmy::dve();
    $id = PriceList::confirmedItem($a);
    $approval = Proposals::approval($a, Proposals::room($a), changePriceCommand($id));

    $result = Proposals::answer($a, Proposals::tradesman($a), $approval, ['decision' => 'approve']);
    app(EventConsumers::class)->run();

    expect($result->ok())->toBeFalse()
        ->and(PriceList::load($a, $id)->unit_price)->toBe(35000);
});

it('odmítnutý návrh cenu nezmění', function () {
    [$a] = Firmy::dve();
    $id = PriceList::confirmedItem($a);
    $approval = Proposals::approval($a, Proposals::room($a), changePriceCommand($id));

    Proposals::answer($a, Proposals::tradesman($a), $approval, ['decision' => 'decline']);
    app(EventConsumers::class)->run();

    expect(PriceList::load($a, $id)->unit_price)->toBe(35000)
        ->and(Proposals::load($a, $approval)->outcome)->toBe(SettlementOutcome::Declined);
});

it('když se položka mezitím změnila, starý souhlas ji nepřepíše a návrh skončí failed', function () {
    [$a] = Firmy::dve();
    $id = PriceList::confirmedItem($a);
    $approval = Proposals::approval($a, Proposals::room($a), changePriceCommand($id));
    PriceList::changePrice($a, $id, 40000);
    $hash = Proposals::load($a, $approval)->payload_hash;

    Proposals::answer($a, Proposals::tradesman($a), $approval, ['decision' => 'approve'], new DeviceSignature($hash, PriceList::SIGNED));
    app(EventConsumers::class)->run();

    expect(PriceList::load($a, $id)->unit_price)->toBe(40000)
        ->and(Proposals::load($a, $approval)->outcome)->toBe(SettlementOutcome::Failed);
});

it('neplatný vstup návrh nezaloží', function (Closure $input) {
    [$a, $b] = Firmy::dve();
    $id = PriceList::confirmedItem($a);
    $foreign = PriceList::confirmedItem($b);
    $command = changePriceCommand($id);
    $command['input'] = $input($command['input'], $foreign);

    $result = Proposals::raise($a, 'approval', ['command' => $command], Proposals::room($a));

    expect($result->ok())->toBeFalse()
        ->and($result->data['code'])->toBeIn(['invalid_payload', 'invalid_price']);
})->with([
    'pole navíc' => [fn (array $input) => [...$input, 'amount' => 1]],
    'chybí verze' => [fn (array $input) => array_diff_key($input, ['expected_version' => 1])],
    'nulová cena' => [fn (array $input) => [...$input, 'unit_price' => 0]],
    'cena textem' => [fn (array $input) => [...$input, 'unit_price' => '380']],
    'neznámý původ' => [fn (array $input) => [...$input, 'origin' => 'photo']],
    'položka není UUID' => [fn (array $input) => [...$input, 'item_id' => 'x']],
    'položka neexistuje' => [fn (array $input) => [...$input, 'item_id' => (string) Str::uuid7()]],
    'položka cizí firmy' => [fn (array $input, string $foreign) => [...$input, 'item_id' => $foreign]],
]);
