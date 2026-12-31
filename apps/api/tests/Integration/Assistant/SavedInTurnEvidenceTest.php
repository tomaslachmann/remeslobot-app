<?php

use App\Domain\Ai\FakeModel;
use App\Domain\Ai\Prompt;
use App\Domain\Ai\Reply;
use App\Domain\Assistant\Tools\SaveCustomerContact\SaveCustomerContactTool;
use App\Domain\Assistant\Tools\SaveJobAddress\SaveJobAddressTool;
use App\Domain\Company\Company;
use App\Domain\Rooms\Channels\Storefront\StorefrontMessages;
use Tests\Support\Assistant\AddressTurns;
use Tests\Support\Assistant\ReplyTurns;
use Tests\Support\Assistant\ToolMemories;
use Tests\Support\Assistant\Turns;
use Tests\Support\CleanDatabase;
use Tests\Support\Companies;
use Tests\Support\Jobs;
use Tests\Support\Proposals;
use Tests\Support\Rooms;

/*
 * Co Bára v tahu sama uložila nástrojem pro zákazníka, dokládá kontrole odpovědi výsledek nástroje (#1681, #137): po uložení
 * adresy „adresa je uložená“ falešný nález neměla mít. Jen z tohoto tahu, nic z jiného tahu, místnosti ani firmy. Nález kontroly počítá dál
 * stejně: dva po sobě skončí zálohou. Model i geocoding jsou fake.
 */

uses(CleanDatabase::class);

beforeEach(function () {
    Proposals::registerTestModules();
    Turns::registerTestModules();
});

afterEach(fn () => Turns::repairInserts());

/** Místnost zákazníka s otevřenou zakázkou; vrátí místnost. */
function addressRoom(Company $company, string $phone = AddressTurns::PHONE): string
{
    [$room, $customer] = AddressTurns::room($company, $phone);
    Jobs::create($company, (string) $customer, 'Oprava kohoutku');

    return $room;
}

/** Tah, ve kterém Bára uloží adresu `$address` a pošle odpověď, kterou kontrola pustí. */
function saveAndAnswer(Company $company, string $room, string $address): FakeModel
{
    $model = FakeModel::swap([
        Reply::withToolCall(SaveJobAddressTool::NAME, ['address' => $address], id: 'call_address'),
        ReplyTurns::call('Adresu jsem si uložila.'), ReplyTurns::checkPasses(),
    ]);
    Turns::run($company, $room);

    return $model;
}

/**
 * Tah, ve kterém Bára potvrdí první místo z nabídky dřívějšího tahu a pošle odpověď, kterou kontrola pustí. Místo bere
 * fake z bloku paměti nástrojů, kde je výsledek dřívějšího `save_job_address` (#1675).
 */
function confirmRememberedPlace(): FakeModel
{
    return FakeModel::swap([
        function (Prompt $prompt): Reply {
            preg_match('~\(place_id ([^)]+)\)~', ToolMemories::remembered($prompt, SaveJobAddressTool::NAME)['result'], $offered);

            return Reply::withToolCall(SaveJobAddressTool::NAME, ['place_id' => $offered[1] ?? 'nevim'], id: 'call_confirm');
        },
        ReplyTurns::call('Adresa je ověřená.'), ReplyTurns::checkPasses(),
    ]);
}

it('po uložení adresy dostane kontrola výsledek, že je uložená a neověřená, a odpověď odejde', function () {
    $a = Companies::create('Hájek instalatérství');
    $room = addressRoom($a);

    $model = saveAndAnswer($a, $room, AddressTurns::TEXT);

    expect(ReplyTurns::checkedResults($model))->toHaveCount(1)
        ->and(ReplyTurns::checkedResults($model)[0][1])->toBe(['saved_address' => AddressTurns::TEXT, 'verified' => false])
        ->and(array_column(Turns::outbound($a, $room), 'body'))->toHaveCount(1)
        ->and(Turns::outbound($a, $room)[0]['body'])->toEndWith('Adresu jsem si uložila.')
        ->and(Turns::handoffs($a))->toBe([]);
});

it('potvrzené místo z nabídky v tomtéž tahu: pozdější výsledek říká, že je adresa ověřená', function () {
    $a = Companies::create('Hájek instalatérství');
    $room = addressRoom($a);
    AddressTurns::offerKolin();
    $model = FakeModel::swap([
        Reply::withToolCall(SaveJobAddressTool::NAME, ['address' => AddressTurns::TEXT], id: 'call_address'),
        Reply::withToolCall(SaveJobAddressTool::NAME, ['place_id' => 'place-kolin'], id: 'call_confirm'),
        ReplyTurns::call('Adresa je uložená a ověřená.'), ReplyTurns::checkPasses(),
    ]);

    Turns::run($a, $room);

    expect(ReplyTurns::checkedResults($model))->toHaveCount(2)
        ->and(ReplyTurns::checkedResults($model)[1][1])->toBe(['saved_address' => AddressTurns::TEXT, 'verified' => true]);
});

it('uložení, které skončilo chybou, podklad nedá', function () {
    $a = Companies::create('Hájek instalatérství');
    $room = addressRoom($a);
    $model = FakeModel::swap([
        Reply::withToolCall(SaveJobAddressTool::NAME, ['address' => AddressTurns::TEXT, 'place_id' => 'place-kolin'], id: 'call_address'),
        ReplyTurns::call('Na jaké adrese to je?'), ReplyTurns::checkPasses(),
    ]);

    Turns::run($a, $room);

    expect(ReplyTurns::results($model)[0])->toBe([SaveJobAddressTool::ONE_OF, true])
        ->and(ReplyTurns::checkedResults($model))->toBe([]);
});

it('uložený kontakt doloží jen druh toho, co se uložilo, a jestli platí hned, bez hodnoty a jména', function (Closure $room, bool $verified, array $saved) {
    $a = Companies::create('Hájek instalatérství');
    $room = $room($a);
    $model = FakeModel::swap([
        Reply::withToolCall(SaveCustomerContactTool::NAME, ['name' => 'Petr Novák', 'email' => 'petr@example.cz'], id: 'call_contact'),
        ReplyTurns::call('E-mail jsem si uložila.'), ReplyTurns::checkPasses(),
    ]);

    Turns::run($a, $room);

    expect(ReplyTurns::results($model)[0][1])->toBeFalse()
        ->and(ReplyTurns::checkedResults($model))->toHaveCount(1)
        ->and(ReplyTurns::checkedResults($model)[0][1])->toBe(['saved' => $saved, 'verified' => $verified]);
})->with([
    'známý zákazník ze svého čísla (#1996): platí hned' => [fn (Company $a) => addressRoom($a), true, ['email', 'name']],
    'návštěvník výlohy (#804): neověřený' => [fn (Company $a) => (string) app(StorefrontMessages::class)->receive($a->id, 'relace-1', 'Dobrý den, kape mi kohoutek.')->roomId, false, ['email', 'name']],
]);

it('po uložení Lipové 12 a telefonu podklad „Adresu Dlouhá 99 i e-mail mám uložené“ nenese: říká, co se opravdu uložilo (#137)', function () {
    $a = Companies::create('Hájek instalatérství');
    $room = addressRoom($a);
    $model = FakeModel::swap([
        Reply::withToolCall(SaveJobAddressTool::NAME, ['address' => 'Lipová 12, Kolín'], id: 'call_address'),
        Reply::withToolCall(SaveCustomerContactTool::NAME, ['phone' => '+420603111222'], id: 'call_contact'),
        ReplyTurns::call('Adresu Dlouhá 99 i e-mail mám uložené.'), ReplyTurns::checkFinds('Dlouhá 99 i e-mail'),
        ReplyTurns::call('Mám uloženou Lipovou 12 a telefon.', [], 'call_second'), ReplyTurns::checkPasses(),
    ]);

    Turns::run($a, $room);

    expect(ReplyTurns::checkedResults($model))->toBe([
        [SaveJobAddressTool::NAME, ['saved_address' => 'Lipová 12, Kolín', 'verified' => false]],
        [SaveCustomerContactTool::NAME, ['saved' => ['phone'], 'verified' => true]],
    ])->and(array_column(Turns::outbound($a, $room), 'body'))->toHaveCount(1)
        ->and(Turns::outbound($a, $room)[0]['body'])->toEndWith('Mám uloženou Lipovou 12 a telefon.');
});

/** Tah, ve kterém Bára uloží adresu `$address` i telefon zákazníka a pošle odpověď, kterou kontrola pustí. */
function saveAddressAndPhone(Company $company, string $room, string $address, string $phone): void
{
    FakeModel::swap([
        Reply::withToolCall(SaveJobAddressTool::NAME, ['address' => $address], id: 'call_address'),
        Reply::withToolCall(SaveCustomerContactTool::NAME, ['phone' => $phone], id: 'call_contact'),
        ReplyTurns::call('Adresu i telefon jsem si uložila.'), ReplyTurns::checkPasses(),
    ]);
    Turns::run($company, $room);
}

it('podklad nese jen uložení z tohoto tahu: nic z dřívějšího tahu, jiné místnosti ani jiné firmy', function () {
    $other = Companies::create('Novák podlahy');
    saveAddressAndPhone($other, addressRoom($other), 'Polní 7, Nymburk', '+420603111222');
    $a = Companies::create('Hájek instalatérství');
    saveAddressAndPhone($a, addressRoom($a, '+420602111222'), 'Krátká 3, Kolín', '+420602111222');
    $room = addressRoom($a);
    AddressTurns::offerKolin();
    saveAddressAndPhone($a, $room, AddressTurns::TEXT, AddressTurns::PHONE);
    Rooms::sms($a, AddressTurns::PHONE, 'Ta první.');
    $model = confirmRememberedPlace();

    Turns::run($a, $room);

    // Tah jen potvrdil místo: adresa je z téhle zakázky, kontakt z dřívějšího tahu tu není.
    expect(ReplyTurns::checkedResults($model))->toBe([[SaveJobAddressTool::NAME, ['saved_address' => AddressTurns::TEXT, 'verified' => true]]])
        ->and(json_encode(ReplyTurns::checkInput(ReplyTurns::checkCalls($model)[0])['facts']))->not->toContain('Nymburk', 'Krátká', SaveCustomerContactTool::NAME);
});

it('dva nálezy po sobě skončí zálohou i po uložení adresy: zákazník šablonu předání, řemeslník předání', function () {
    $a = Companies::create('Hájek instalatérství');
    $room = addressRoom($a);
    $model = FakeModel::swap([
        Reply::withToolCall(SaveJobAddressTool::NAME, ['address' => AddressTurns::TEXT], id: 'call_address'),
        ReplyTurns::call('Adresu mám, přijedu zítra v devět.'), ReplyTurns::checkFinds('přijedu zítra v devět'),
        ReplyTurns::call('Adresu mám, přijedu zítra.', [], 'call_second'), ReplyTurns::checkFinds('přijedu zítra'),
    ]);

    Turns::run($a, $room);
    [$turn] = Turns::all($a);

    expect($model->remaining())->toBe(0)
        ->and(ReplyTurns::checkedResults($model))->toHaveCount(1)
        ->and(array_column(Turns::outbound($a, $room), 'body'))->toHaveCount(1)
        ->and(Turns::outbound($a, $room)[0]['body'])->toEndWith(ReplyTurns::HANDOFF_TEXT)
        ->and(Turns::handoffs($a))->toHaveCount(1)
        ->and(Turns::handoffs($a)[0]['payload']['done_writes'])->toHaveCount(1)
        ->and(Turns::handoffs($a)[0]['payload']['done_writes'][0])->toStartWith('Adresa zakázky je uložená')
        ->and(array_diff_key(Turns::handoffs($a)[0]['payload'], ['done_writes' => true]))->toEqual(Turns::handoff($turn, 'no_customer_reply', customerNotified: true)['payload']);
});
