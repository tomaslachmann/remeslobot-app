<?php

use App\Domain\Ai\FakeModel;
use App\Domain\Ai\Prompt;
use App\Domain\Ai\Reply;
use App\Domain\Assistant\ClaimChecks\ClaimCheck;
use App\Domain\Assistant\Tools\SaveCustomerContact\SaveCustomerContactTool;
use App\Domain\Assistant\Tools\SaveJobAddress\SaveJobAddressTool;
use App\Domain\Company\Company;
use App\Domain\Rooms\Channels\Storefront\StorefrontMessages;
use Tests\Support\Assistant\AddressTurns;
use Tests\Support\Assistant\BlindFake\BlindFake;
use Tests\Support\Assistant\ReplyTurns;
use Tests\Support\Assistant\ToolMemories;
use Tests\Support\Assistant\Turns;
use Tests\Support\CleanDatabase;
use Tests\Support\Companies;
use Tests\Support\Jobs;
use Tests\Support\Proposals;
use Tests\Support\Rooms;

/*
 * Co Bára v tahu sama uložila nástrojem pro zákazníka, dostane kontrola odpovědi jako podklad `saved_in_turn` (#1681):
 * po uložení adresy „adresa je uložená“ falešný nález neměla mít. Podklad skládá nástroj ze vstupu svých úspěšných
 * volání v tomhle tahu (`CheckEvidence`, #1208), nic z jiného tahu, místnosti ani firmy. Nález kontroly počítá dál
 * stejně: dva po sobě skončí zálohou. Model i geocoding jsou fake.
 */

uses(CleanDatabase::class);

beforeEach(function () {
    Proposals::registerTestModules();
    Turns::registerTestModules();
});

afterEach(fn () => Turns::repairInserts());

/**
 * Podklady `saved_in_turn` z prvního kontrolního volání.
 *
 * @return list<array<string, mixed>>
 */
function savedFacts(FakeModel $model): array
{
    $facts = ReplyTurns::checkInput(ReplyTurns::checkCalls($model)[0])['facts'];

    return array_values(array_filter($facts, fn (array $fact) => $fact['kind'] === ClaimCheck::SAVED_IN_TURN));
}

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

it('po uložení adresy dostane kontrola podklad s uloženou adresou a odpověď odejde', function () {
    $a = Companies::create('Hájek instalatérství');
    $room = addressRoom($a);

    $model = saveAndAnswer($a, $room, AddressTurns::TEXT);

    expect(savedFacts($model))->toBe([['kind' => ClaimCheck::SAVED_IN_TURN, 'content' => ['tool' => SaveJobAddressTool::NAME, 'address' => AddressTurns::TEXT, 'verified' => false]]])
        ->and(array_column(Turns::outbound($a, $room), 'body'))->toHaveCount(1)
        ->and(Turns::outbound($a, $room)[0]['body'])->toEndWith('Adresu jsem si uložila.')
        ->and(Turns::handoffs($a))->toBe([]);
});

it('samotné potvrzení místa dá podklad s ověřenou adresou bez prázdného textu adresy', function () {
    $a = Companies::create('Hájek instalatérství');
    $room = addressRoom($a);
    AddressTurns::offerKolin();
    saveAndAnswer($a, $room, AddressTurns::TEXT);
    Rooms::sms($a, AddressTurns::PHONE, 'Ta první.');
    $model = confirmRememberedPlace();

    Turns::run($a, $room);

    expect(savedFacts($model))->toBe([['kind' => ClaimCheck::SAVED_IN_TURN, 'content' => ['tool' => SaveJobAddressTool::NAME, 'verified' => true]]]);
});

it('potvrzené místo z nabídky v tomtéž tahu dá podklad s ověřenou adresou', function () {
    $a = Companies::create('Hájek instalatérství');
    $room = addressRoom($a);
    AddressTurns::offerKolin();
    $model = FakeModel::swap([
        Reply::withToolCall(SaveJobAddressTool::NAME, ['address' => AddressTurns::TEXT], id: 'call_address'),
        Reply::withToolCall(SaveJobAddressTool::NAME, ['place_id' => 'place-kolin'], id: 'call_confirm'),
        ReplyTurns::call('Adresa je uložená a ověřená.'), ReplyTurns::checkPasses(),
    ]);

    Turns::run($a, $room);

    expect(savedFacts($model))->toBe([['kind' => ClaimCheck::SAVED_IN_TURN, 'content' => ['tool' => SaveJobAddressTool::NAME, 'address' => AddressTurns::TEXT, 'verified' => true]]]);
});

it('adresu, kterou tah opravil, podklad nenese: platí poslední uložený text', function () {
    $a = Companies::create('Hájek instalatérství');
    $room = addressRoom($a);
    $model = FakeModel::swap([
        Reply::withToolCall(SaveJobAddressTool::NAME, ['address' => 'Krátká 3, Kolín'], id: 'call_first'),
        Reply::withToolCall(SaveJobAddressTool::NAME, ['address' => AddressTurns::TEXT], id: 'call_fixed'),
        ReplyTurns::call('Adresu jsem si opravila.'), ReplyTurns::checkPasses(),
    ]);

    Turns::run($a, $room);

    expect(savedFacts($model))->toBe([['kind' => ClaimCheck::SAVED_IN_TURN, 'content' => ['tool' => SaveJobAddressTool::NAME, 'address' => AddressTurns::TEXT, 'verified' => false]]]);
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
        ->and(savedFacts($model))->toBe([]);
});

it('uložený kontakt doloží jen jeho druh a jestli platí hned, bez hodnoty a jména', function (Closure $room, bool $verified) {
    $a = Companies::create('Hájek instalatérství');
    $room = $room($a);
    $model = FakeModel::swap([
        Reply::withToolCall(SaveCustomerContactTool::NAME, ['name' => 'Petr Novák', 'email' => 'petr@example.cz'], id: 'call_contact'),
        ReplyTurns::call('E-mail jsem si uložila.'), ReplyTurns::checkPasses(),
    ]);

    Turns::run($a, $room);

    expect(ReplyTurns::results($model)[0][1])->toBeFalse()
        ->and(savedFacts($model))->toBe([['kind' => ClaimCheck::SAVED_IN_TURN, 'content' => ['tool' => SaveCustomerContactTool::NAME, 'saved' => ['email'], 'verified' => $verified]]])
        ->and(json_encode(savedFacts($model)))->not->toContain('petr@example.cz', 'Novák');
})->with([
    'známý zákazník ze svého čísla (#1996): platí hned' => [fn (Company $a) => addressRoom($a), true],
    'návštěvník výlohy (#804): neověřený' => [fn (Company $a) => (string) app(StorefrontMessages::class)->receive($a->id, 'relace-1', 'Dobrý den, kape mi kohoutek.')->roomId, false],
]);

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

    // Tah jen potvrdil místo: adresa ani kontakt z dřívějšího tahu, jiné místnosti či firmy by se ukázaly jako `address` nebo jako druh v `saved`.
    expect(savedFacts($model))->toBe([['kind' => ClaimCheck::SAVED_IN_TURN, 'content' => ['tool' => SaveJobAddressTool::NAME, 'verified' => true]]])
        ->and(json_encode(ReplyTurns::checkInput(ReplyTurns::checkCalls($model)[0])['facts']))->not->toContain('Nymburk', 'Krátká', 'Dlouhá', SaveCustomerContactTool::NAME);
});

it('neúspěšné potvrzení místa podklad neověří: zůstane uložený text a verified false', function () {
    $a = Companies::create('Hájek instalatérství');
    $room = addressRoom($a);
    AddressTurns::offerKolin();
    $model = FakeModel::swap([
        Reply::withToolCall(SaveJobAddressTool::NAME, ['address' => AddressTurns::TEXT], id: 'call_address'),
        Reply::withToolCall(SaveJobAddressTool::NAME, ['place_id' => 'place-praha'], id: 'call_confirm'),
        ReplyTurns::call('Adresu jsem si uložila.'), ReplyTurns::checkPasses(),
    ]);
    BlindFake::knows('place-praha', 'místo mimo nabídku: test hlídá, že odmítnuté potvrzení podklad neověří');

    Turns::run($a, $room);

    expect(ReplyTurns::results($model)[1][1])->toBeTrue()
        ->and(ReplyTurns::results($model)[1][0])->toStartWith('Adresa se neověřila')
        ->and(savedFacts($model))->toBe([['kind' => ClaimCheck::SAVED_IN_TURN, 'content' => ['tool' => SaveJobAddressTool::NAME, 'address' => AddressTurns::TEXT, 'verified' => false]]]);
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
        ->and(savedFacts($model))->toHaveCount(1)
        ->and(array_column(Turns::outbound($a, $room), 'body'))->toHaveCount(1)
        ->and(Turns::outbound($a, $room)[0]['body'])->toEndWith(ReplyTurns::HANDOFF_TEXT)
        ->and(Turns::handoffs($a))->toHaveCount(1)
        ->and(Turns::handoffs($a)[0]['payload']['done_writes'])->toHaveCount(1)
        ->and(Turns::handoffs($a)[0]['payload']['done_writes'][0])->toStartWith('Adresa zakázky je uložená')
        ->and(array_diff_key(Turns::handoffs($a)[0]['payload'], ['done_writes' => true]))->toEqual(Turns::handoff($turn, 'no_customer_reply', customerNotified: true)['payload']);
});
