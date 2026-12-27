<?php

use App\Domain\Actions\Actor;
use App\Domain\Company\Actions\SwitchReducedMode;
use App\Domain\Company\ReducedMode\Reasons\AccountDeletion\AccountDeletionReason;
use App\Domain\Company\ReducedMode\Reasons\HardCap\HardCapReason;
use App\Domain\Company\ReducedMode\Reasons\PaymentFailed\PaymentFailedReason;
use App\Domain\Company\ReducedMode\Reasons\TrialEnd\TrialEndReason;
use Carbon\CarbonImmutable;
use Illuminate\Testing\TestResponse;
use Tests\Support\ApiContract;
use Tests\Support\BusinessRegister\CompanyDetailsApi;
use Tests\Support\CleanDatabase;
use Tests\Support\Companies;
use Tests\Support\CompanyActions;
use Tests\Support\CompanySpends;
use Tests\Support\Conversations;
use Tests\Support\Subscriptions;

/*
 * Čtení nahlas v úsporném režimu (#2475) a na tvrdém stropu útraty (#2471): API ho odmítne dřív, než služba `voice`
 * zavolá poskytovatele, a aplikace to u odpovědi ví předem i s důvodem. Strop je z konfigurace (300 Kč), kurz 20 Kč/USD.
 */

uses(CleanDatabase::class);

const READ_ALOUD_PATH = '/companies/{company}/conversation/entries/{entry}/speech';
const READ_ALOUD_BLOCKED = 'Útrata za AI dosáhla tvrdého stropu. Začátkem dalšího měsíce se to samo vrátí.';

beforeEach(function () {
    $this->travelTo(CarbonImmutable::parse('2026-11-20 10:00', 'Europe/Prague'));
    config(['speech.language' => 'cs-CZ', 'speech.voices' => ['bara' => 'HlasBary', 'eva' => null]]);
    ['token' => $this->token, 'company' => $this->companyId, 'user' => $user] = CompanyDetailsApi::owner($this);
    $this->userId = $user->id;
    $this->company = Companies::find($this->companyId);
    $this->entry = (string) Conversations::assistantText($this->company, $this->userId, 'Zítra v 9:00 u Nováka.')->data['entry_id'];
    $this->mine = (string) Conversations::append(Actor::tradesman($this->companyId, $this->userId), $this->userId, 'text_user', ['text' => 'Díky.'])->data['entry_id'];
});

function readAloud(object $test, string $entry): TestResponse
{
    return $test->withToken($test->token)->getJson("/api/companies/{$test->companyId}/conversation/entries/{$entry}/speech");
}

/** @return list<array<string, mixed>> jen pole o čtení nahlas u záznamů dneška */
function readAloudFields(object $test): array
{
    $day = $test->withToken($test->token)->getJson("/api/companies/{$test->companyId}/conversation/day")->assertOk();
    ApiContract::matches($day, 'GET', '/companies/{company}/conversation/day');

    return array_map(fn (array $entry) => array_intersect_key($entry, ['read_aloud' => 1, 'read_aloud_blocked' => 1]), $day->json('entries'));
}

it('na tvrdém stropu API čtení odmítne bez textu i útraty a po uvolnění zase čte', function () {
    CompanySpends::spentToday($this->company, 300);
    $before = CompanySpends::of($this->company)->all();

    $refused = readAloud($this, $this->entry);

    $refused->assertUnprocessable()->assertExactJson(['code' => 'read_aloud_reduced_mode', 'message' => READ_ALOUD_BLOCKED]);
    ApiContract::matches($refused, 'GET', READ_ALOUD_PATH);
    expect(CompanySpends::of($this->company)->all())->toEqual($before);

    $this->travelTo(CarbonImmutable::parse('2026-12-01 10:00', 'Europe/Prague'));
    readAloud($this, $this->entry)->assertOk()->assertJsonPath('voice', 'HlasBary');
});

it('záznam, který se nečte, je 404 i na tvrdém stropu', function () {
    CompanySpends::spentToday($this->company, 300);

    readAloud($this, $this->mine)->assertNotFound();
});

it('pod tvrdým stropem aplikace důvod nedostane a čte se', function (int $crowns) {
    CompanySpends::spentToday($this->company, $crowns);

    expect(readAloudFields($this))->toBe([['read_aloud' => true], []]);
    readAloud($this, $this->entry)->assertOk();
})->with(['bez útraty' => 0, 'měkký strop' => 299]);

it('na tvrdém stropu aplikace dostane důvod předem, jen u odpovědi, kterou jde přečíst', function () {
    CompanySpends::spentToday($this->company, 300);

    expect(readAloudFields($this))->toBe([['read_aloud' => true, 'read_aloud_blocked' => READ_ALOUD_BLOCKED], []]);

    config(['speech.voices.bara' => null]);
    expect(readAloudFields($this))->toBe([[], []]);
});

it('v úsporném režimu s jakýmkoli důvodem API čtení odmítne, aplikace zná důvod předem a po návratu se zase čte', function (string $reason, string $sentence) {
    Subscriptions::payments(true);
    CompanyActions::run($this->company, SwitchReducedMode::enter($reason));

    expect(readAloudFields($this))->toBe([['read_aloud' => true, 'read_aloud_blocked' => $sentence], []]);
    $refused = readAloud($this, $this->entry);
    $refused->assertUnprocessable()->assertExactJson(['code' => 'read_aloud_reduced_mode', 'message' => $sentence]);
    ApiContract::matches($refused, 'GET', READ_ALOUD_PATH);
    expect(CompanySpends::of($this->company)->all())->toBe([]);

    CompanyActions::run($this->company, SwitchReducedMode::leave($reason));

    expect(readAloudFields($this))->toBe([['read_aloud' => true], []]);
    readAloud($this, $this->entry)->assertOk();
})->with([
    'konec zkušebního období' => [TrialEndReason::NAME, 'Skončilo zkušební období.'],
    'neprošlá platba' => [PaymentFailedReason::NAME, 'Neprošla platba předplatného.'],
    'účet ke smazání' => [AccountDeletionReason::NAME, 'Účet je ke smazání.'],
    'útrata, i když nový měsíc útratu ještě nemá' => [HardCapReason::NAME, READ_ALOUD_BLOCKED],
]);

it('útrata nad stropem jiný důvod úsporného režimu nepřepíše', function () {
    Subscriptions::payments(true);
    CompanyActions::run($this->company, SwitchReducedMode::enter(PaymentFailedReason::NAME));
    CompanySpends::spentToday($this->company, 300);

    expect(readAloudFields($this)[0]['read_aloud_blocked'])->toBe('Neprošla platba předplatného.');
    readAloud($this, $this->entry)->assertUnprocessable()->assertJsonPath('message', 'Neprošla platba předplatného.');
});
