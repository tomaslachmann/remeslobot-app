<?php

use App\Domain\Actions\Outcome;
use App\Domain\Company\Company;
use App\Domain\Events\EventConsumers;
use App\Domain\PriceList\PriceListItemState;
use App\Domain\Proposals\Commands\ConfirmPriceListItem\ConfirmPriceListItemCommand;
use App\Domain\Proposals\DeviceSignature;
use App\Domain\Proposals\Proposal;
use App\Domain\Proposals\ProposalSignature;
use App\Domain\Proposals\SettlementOutcome;
use App\Support\Tenancy\CompanyContext;
use Illuminate\Support\Str;
use Tests\Support\Actions\RunStatement;
use Tests\Support\CleanDatabase;
use Tests\Support\Companies;
use Tests\Support\CompanyActions;
use Tests\Support\PriceList;
use Tests\Support\Proposals;
use Tests\Support\Proposals\AcceptSignatures;

/*
 * „Uložit do ceníku?“ (#524, #1480): nepotvrzená položka se potvrdí až souhlasem s podpisem, se sazbou DPH z karty.
 * Exekutor je konzument logu, proto se skutečným commitem.
 */

uses(CleanDatabase::class);

beforeEach(function () {
    Proposals::registerTestModules();
    PriceList::acceptSignatures();
});

it('souhlas s podpisem položku potvrdí se sazbou z karty, podpis se ověřuje nad souhlasem', function (string $vatCode) {
    [$a, $id] = PriceList::payerItem();
    $approval = Proposals::approval($a, Proposals::room($a), PriceList::confirmCommand($id, $vatCode), text: null);
    $proposal = Proposals::load($a, $approval);
    AcceptSignatures::$messages = [];

    expect($proposal->requires_signature)->toBeTrue()
        ->and(PriceList::load($a, $id)->state)->toBe(PriceListItemState::Unconfirmed);

    PriceList::approveSigned($a, $approval);
    $message = ProposalSignature::message($a->id, $approval, $proposal->payload_hash, ['decision' => 'approve']);

    expect(PriceList::load($a, $id))->state->toBe(PriceListItemState::Confirmed)->vat_code->toBe($vatCode)->version->toBe(2)->unit_price->toBe(35000)
        ->and(Proposals::load($a, $approval)->outcome)->toBe(SettlementOutcome::Approved)
        ->and(AcceptSignatures::$messages)->toBe([$message, $message])
        ->and(CompanyActions::events($a, 'price_list_item.confirmed')[0]['payload'])->toEqual(['unit_price' => 35000, 'vat_code' => $vatCode]);
})->with(['výchozí sazba' => ['standard'], 'sazba změněná v rozhovoru' => ['reduced']]);

it('neplátce potvrdí položku bez sazby', function () {
    [$a] = Companies::two();
    $id = PriceList::item($a);

    PriceList::approveSigned($a, Proposals::approval($a, Proposals::room($a), PriceList::confirmCommand($id, null), text: null));

    expect(PriceList::load($a, $id))->state->toBe(PriceListItemState::Confirmed)->vat_code->toBeNull();
});

it('odmítnutý návrh, souhlas bez podpisu ani uživatel mimo firmu položku nepotvrdí', function (string $case) {
    [$a, $id] = PriceList::payerItem();
    $approval = Proposals::approval($a, Proposals::room($a), PriceList::confirmCommand($id, 'reduced'), text: null);
    $hash = Proposals::load($a, $approval)->payload_hash;
    [$b] = Companies::two();

    match ($case) {
        'decline' => Proposals::answer($a, PriceList::member($a), $approval, ['decision' => 'decline']),
        'unsigned' => Proposals::answer($a, PriceList::member($a), $approval, ['decision' => 'approve']),
        'foreign' => Proposals::answer($a, PriceList::member($b), $approval, ['decision' => 'approve'], new DeviceSignature($hash, PriceList::SIGNED)),
    };
    app(EventConsumers::class)->run();

    expect(PriceList::load($a, $id))->state->toBe(PriceListItemState::Unconfirmed)->vat_code->toBe('standard')->version->toBe(1);
})->with(['odmítnutí' => ['decline'], 'bez podpisu' => ['unsigned'], 'cizí uživatel' => ['foreign']]);

it('položka změněná mezitím nebo firma, která přestala být plátcem: nic se nezapíše a návrh skončí failed', function (Closure $meanwhile) {
    [$a, $id] = PriceList::payerItem();
    $approval = Proposals::approval($a, Proposals::room($a), PriceList::confirmCommand($id), text: null);
    $meanwhile($a, $id);

    PriceList::approveSigned($a, $approval);

    expect(Proposals::load($a, $approval)->outcome)->toBe(SettlementOutcome::Failed)
        ->and(PriceList::load($a, $id)->state)->toBe(PriceListItemState::Unconfirmed)
        ->and(CompanyActions::events($a, 'price_list_item.confirmed'))->toBe([]);
})->with([
    'položka se mezitím změnila' => [fn (Company $a, string $id) => PriceList::changePrice($a, $id, 40000, version: 1)],
    'firma přestala být plátcem' => [fn (Company $a) => PriceList::vatPayer($a, false)],
]);

it('neproveditelný návrh nevznikne', function (Closure $input, string $code) {
    [$a, $id] = PriceList::payerItem();
    $foreign = PriceList::item(Companies::two()[1]);
    $confirmed = CompanyActions::string(PriceList::add($a, 'Lišty', vatCode: 'standard')->data['item_id'] ?? null, 'Položka nevznikla.');
    PriceList::confirm($a, $confirmed);
    $command = PriceList::confirmCommand($id);
    $command['input'] = $input($command['input'], $foreign, $confirmed);

    $result = Proposals::raise($a, 'approval', ['command' => $command], Proposals::room($a));

    expect($result->outcome)->toBe(Outcome::Rejected)
        ->and($result->data['code'])->toBe($code);
})->with([
    'pole navíc' => [fn (array $input) => [...$input, 'unit_price' => 1], 'invalid_payload'],
    'chybí sazba' => [fn (array $input) => array_diff_key($input, ['vat_code' => 1]), 'invalid_payload'],
    'sazba číslem' => [fn (array $input) => [...$input, 'vat_code' => 21], 'invalid_payload'],
    'položka není UUID' => [fn (array $input) => [...$input, 'item_id' => 'x'], 'invalid_payload'],
    'položka neexistuje' => [fn (array $input) => [...$input, 'item_id' => (string) Str::uuid7()], 'invalid_payload'],
    'položka cizí firmy' => [fn (array $input, string $foreign) => [...$input, 'item_id' => $foreign], 'invalid_payload'],
    'jiná verze než položka' => [fn (array $input) => [...$input, 'expected_version' => 2], 'stale_version'],
    'položka už je potvrzená' => [fn (array $input, string $foreign, string $confirmed) => [...$input, 'item_id' => $confirmed, 'expected_version' => 2], 'already_confirmed'],
    'plátce bez sazby' => [fn (array $input) => [...$input, 'vat_code' => null], 'vat_code_required'],
    'sazba, kterou tabulka nezná' => [fn (array $input) => [...$input, 'vat_code' => 'super_reduced'], 'vat_rate_not_found'],
]);

it('neplátce návrh se sazbou nezaloží', function () {
    [$a] = Companies::two();
    $id = PriceList::item($a);

    expect(Proposals::raise($a, 'approval', ['command' => PriceList::confirmCommand($id, 'standard')], Proposals::room($a))->data['code'] ?? null)->toBe('vat_code_not_applicable');
});

it('text karty ukáže název, cenu za jednotku podle základu ceny firmy a sazbu ke dnešku firmy', function (bool $payer, string $basis, ?string $vatCode, string $text) {
    [$a] = Companies::two();
    PriceList::run($a, new RunStatement('update companies set vat_payer = ?, price_basis = ? where id = ?', [$payer ? 'true' : 'false', $basis, $a->id]));
    $id = CompanyActions::string(PriceList::add($a, vatCode: $payer ? 'standard' : null)->data['item_id'] ?? null, 'Položka nevznikla.');
    $command = PriceList::confirmCommand($id, $vatCode);

    expect(CompanyContext::run($a->id, fn () => app(ConfirmPriceListItemCommand::class)->text($command['input'])))->toBe($text)
        ->and(Proposals::load($a, Proposals::approval($a, Proposals::room($a), $command, text: null))->payload['text'] ?? null)->toBe($text);
})->with([
    'plátce, ceny bez DPH, základní sazba' => [true, 'net', 'standard', 'Uložit do ceníku „Pokládka vinylu“ za 350 Kč/m² bez DPH, DPH 21 %?'],
    'plátce, ceny bez DPH, snížená sazba' => [true, 'net', 'reduced', 'Uložit do ceníku „Pokládka vinylu“ za 350 Kč/m² bez DPH, DPH 12 %?'],
    'plátce, ceny s DPH' => [true, 'gross', 'standard', 'Uložit do ceníku „Pokládka vinylu“ za 350 Kč/m² včetně DPH 21 %?'],
    'neplátce' => [false, 'net', null, 'Uložit do ceníku „Pokládka vinylu“ za 350 Kč/m², bez DPH?'],
]);

it('schválení s textem, který neodpovídá vstupu, nevznikne', function () {
    [$a, $id] = PriceList::payerItem();

    $result = Proposals::raise($a, 'approval', ['text' => 'Uložit do ceníku „Pokládka vinylu“ za 350 Kč/m² bez DPH, DPH 12 %?', 'command' => PriceList::confirmCommand($id)], Proposals::room($a));

    expect($result->data['code'] ?? null)->toBe('invalid_payload')
        ->and(CompanyContext::run($a->id, fn () => Proposal::query()->count()))->toBe(0);
});
