<?php

use App\Domain\Actions\Actor;
use App\Domain\Actions\Outcome;
use App\Domain\Events\EventConsumers;
use App\Domain\PriceList\Actions\ChangePriceListItemPrice;
use App\Domain\PriceList\PriceListItem;
use App\Domain\PriceList\PriceListItemOrigin;
use App\Domain\Proposals\Commands\ApprovedCommand;
use App\Domain\Proposals\DeviceSignature;
use App\Domain\Proposals\ProposalSignature;
use App\Domain\Proposals\SettlementOutcome;
use App\Domain\Proposals\Subjects\SubjectRef;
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

it('člen firmy schválí návrh: návrh ceník nezmění, souhlas s podpisem ano a podpis se ověřuje nad souhlasem', function (string $role) {
    [$a] = Firmy::dve();
    $id = PriceList::confirmedItem($a);
    $room = Proposals::room($a);
    $user = Firmy::user();
    Firmy::clen($a, $user, $role);
    AcceptSignatures::$messages = [];

    $approval = Proposals::approval($a, $room, changePriceCommand($id));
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
    [$a, $b] = Firmy::dve();
    $id = PriceList::confirmedItem($a);
    $approval = Proposals::approval($a, Proposals::room($a), changePriceCommand($id));
    $hash = Proposals::load($a, $approval)->payload_hash;

    Proposals::answer($a, PriceList::member($b), $approval, ['decision' => 'approve'], new DeviceSignature($hash, PriceList::SIGNED));
    app(EventConsumers::class)->run();

    expect(PriceList::load($a, $id)->unit_price)->toBe(35000)
        ->and(Proposals::load($a, $approval)->outcome)->toBe(SettlementOutcome::Failed);
});

it('souhlas s návrhem nejde přenést na jinou položku ani cenu', function () {
    [$a] = Firmy::dve();
    $id = PriceList::confirmedItem($a);
    $other = PriceList::confirmedItem($a, 'Stěrka', 18000);
    $approval = Proposals::approval($a, Proposals::room($a), changePriceCommand($id));
    $hash = Proposals::load($a, $approval)->payload_hash;
    $approved = ProposalSignature::message($a->id, $approval, $hash, ['decision' => 'approve']);
    $actor = Actor::tradesman($a->id, PriceList::member($a));
    AcceptSignatures::$messages = [];

    // Falešný verifikátor pustí každý podpis `valid`, proto se porovnává zpráva, kterou by ověřil
    // skutečný: akce mimo návrh podepisuje svůj obsah, ne souhlas s návrhem.
    PriceList::changePrice($a, $other, 1, actor: $actor);
    PriceList::changePrice($a, $id, 1, actor: $actor);

    $command = new ApprovedCommand($a->id, $actor->id, $approval, $hash, new SubjectRef('room', (string) Str::uuid7()), changePriceCommand($id)['input'], ['decision' => 'approve'], 'klic');
    $fromProposal = ChangePriceListItemPrice::fromApproved($command);

    expect(AcceptSignatures::$messages)->toHaveCount(2)
        ->and(AcceptSignatures::$messages)->not->toContain($approved)
        ->and($fromProposal->signedMessage($actor))->toBe($approved)
        ->and($fromProposal)->itemId->toBe($id)->unitPrice->toBe(38000)->expectedVersion->toBe(2);
});

it('souhlas bez podpisu cenu nezmění', function () {
    [$a] = Firmy::dve();
    $id = PriceList::confirmedItem($a);
    $approval = Proposals::approval($a, Proposals::room($a), changePriceCommand($id));

    $result = Proposals::answer($a, PriceList::member($a), $approval, ['decision' => 'approve']);
    app(EventConsumers::class)->run();

    expect($result->ok())->toBeFalse()
        ->and(PriceList::load($a, $id)->unit_price)->toBe(35000);
});

it('odmítnutý návrh cenu nezmění', function () {
    [$a] = Firmy::dve();
    $id = PriceList::confirmedItem($a);
    $approval = Proposals::approval($a, Proposals::room($a), changePriceCommand($id));

    Proposals::answer($a, PriceList::member($a), $approval, ['decision' => 'decline']);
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

    Proposals::answer($a, PriceList::member($a), $approval, ['decision' => 'approve'], new DeviceSignature($hash, PriceList::SIGNED));
    app(EventConsumers::class)->run();

    expect(PriceList::load($a, $id)->unit_price)->toBe(40000)
        ->and(Proposals::load($a, $approval)->outcome)->toBe(SettlementOutcome::Failed);
});

it('neproveditelný návrh nevznikne', function (Closure $input, string $code) {
    [$a, $b] = Firmy::dve();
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
    'neznámý původ' => [fn (array $input) => [...$input, 'origin' => 'photo'], 'invalid_payload'],
    'položka není UUID' => [fn (array $input) => [...$input, 'item_id' => 'x'], 'invalid_payload'],
    'položka neexistuje' => [fn (array $input) => [...$input, 'item_id' => (string) Str::uuid7()], 'invalid_payload'],
    'položka cizí firmy' => [fn (array $input, string $foreign) => [...$input, 'item_id' => $foreign], 'invalid_payload'],
    'jiná verze než položka' => [fn (array $input) => [...$input, 'expected_version' => 1], 'stale_version'],
    'stejná cena jako položka' => [fn (array $input) => [...$input, 'unit_price' => 35000], 'price_unchanged'],
    'cena nad 2^53 − 1' => [fn (array $input) => [...$input, 'unit_price' => PriceListItem::MAX_PRICE + 1], 'invalid_price'],
]);

it('návrh na nulovou cenu vznikne', function () {
    [$a] = Firmy::dve();
    $id = PriceList::confirmedItem($a);

    $result = Proposals::raise($a, 'approval', ['command' => changePriceCommand($id, price: 0)], Proposals::room($a));

    expect($result->ok())->toBeTrue();
});
