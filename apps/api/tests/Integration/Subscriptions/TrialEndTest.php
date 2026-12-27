<?php

use App\Domain\Actions\Actor;
use App\Domain\Ai\FakeModel;
use App\Domain\Assistant\Replies\ReceiptConfirmationTemplate;
use App\Domain\Company\Actions\SwitchReducedMode;
use App\Domain\Company\Company;
use App\Domain\Company\CompanyMode;
use App\Domain\Company\ReducedMode\Reasons\AccountDeletion\AccountDeletionReason;
use App\Domain\Company\ReducedMode\Reasons\HardCap\HardCapReason;
use App\Domain\Company\ReducedMode\Reasons\TrialEnd\EndTrial;
use App\Domain\Company\ReducedMode\Reasons\TrialEnd\TrialEndReason;
use App\Domain\Subscriptions\Arrears\ArrearsNotices;
use App\Domain\Subscriptions\Gateways\Fake\FakeGateway;
use App\Domain\Subscriptions\Periods\Month\MonthlyBilling;
use App\Support\Tenancy\CompanyContext;
use App\Support\Tenancy\Connections;
use Carbon\CarbonImmutable;
use Illuminate\Console\Scheduling\Event;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;
use Tests\Support\AppProcess;
use Tests\Support\Assistant\Turns;
use Tests\Support\CleanDatabase;
use Tests\Support\Companies;
use Tests\Support\CompanyActions;
use Tests\Support\CompanySpends;
use Tests\Support\Proposals;
use Tests\Support\Rooms\RecordingOutbound;
use Tests\Support\Subscriptions;

/*
 * Konec zkušebního období (#316, šev 1): hodinový příkaz převede firmu bez předplatného do úsporného režimu s důvodem
 * `trial_end`, i když ji v něm už drží tvrdý strop, a přijatá platba ji vrátí mezi platící. S vypnutými platbami nic.
 * Firma začíná 25. 10. 2026 v 10:30, zkušební období jí končí 25. 11. 2026 v 10:30.
 */

uses(CleanDatabase::class);

/** Věty schválené zakladatelem 27. 12. 2026 (PR #2489). */
const TRIAL_ENDED = 'Skončilo zkušební období. Zákazníkům teď jen potvrzuji příjem zpráv a předávám ti je. Jakmile předplatné zaplatíš, pojedu zase naplno.';

const TRIAL_ENDED_FORMAL = 'Skončilo zkušební období. Zákazníkům teď jen potvrzuji příjem zpráv a předávám vám je. Jakmile předplatné zaplatíte, pojedu zase naplno.';

const TRIAL_PAYMENT_FAILED = 'Platba předplatného neprošla. Zákazníkům dál jen potvrzuji příjem zpráv a předávám ti je. Jakmile platba přijde, pojedu zase naplno.';

const TRIAL_RESTORED = 'Platba předplatného přišla, díky. Zákazníkům zase odpovídám naplno.';

const TRIAL_CAPPED = 'Platba předplatného přišla, díky. Můj měsíční objem je ale vyčerpaný, takže do konce měsíce zákazníkům dál jen potvrdím příjem zpráv a předám ti je; začátkem dalšího měsíce zase pojedu naplno.';

beforeEach(function () {
    Subscriptions::payments();
    config([FakeGateway::SECRET_CONFIG => bin2hex(random_bytes(32))]);
    trialAt('2026-10-25 10:30');
    $this->company = Companies::create('Hájek podlahy');
    $this->subscriptionId = Subscriptions::start($this->company)->data['subscription_id'];
    $this->owner = Companies::user();
    Companies::addMember($this->company, $this->owner);
});

function trialAt(string $local): void
{
    test()->travelTo(CarbonImmutable::parse($local, 'Europe/Prague'));
}

/** Běh hodinového příkazu v daný místní čas. */
function trialRun(string $local): void
{
    trialAt($local);
    test()->artisan('companies:trial-end')->assertSuccessful();
}

/** Běh hodinového příkazu o neprošlých platbách v daný místní čas. */
function trialUnpaidRun(string $local): void
{
    trialAt($local);
    test()->artisan('subscriptions:unpaid')->assertSuccessful();
}

/** Podepsaný webhook fake poskytovatele o přijaté nebo neprošlé platbě v daný místní čas; `$moment`, když platba proběhla dřív. */
function trialWebhook(string $type, string $local, string $paymentId = 'pay_1', ?string $moment = null): void
{
    trialAt($local);
    $moment = CarbonImmutable::parse($moment ?? $local, 'Europe/Prague')->toIso8601String();
    $body = json_encode([
        'id' => "evt_{$paymentId}", 'type' => $type, 'payment_id' => $paymentId, 'company_id' => test()->company->id, 'subscription_id' => test()->subscriptionId,
        ...($type === FakeGateway::PAID ? ['billing_period' => MonthlyBilling::NAME, 'amount' => 60_379, 'currency' => 'CZK', 'paid_at' => $moment] : ['failed_at' => $moment]),
    ], JSON_THROW_ON_ERROR);
    test()->call('POST', '/api/webhooks/subscription-payments/fake', [], [], [], [
        'CONTENT_TYPE' => 'application/json', 'HTTP_ACCEPT' => 'application/json', 'HTTP_X_FAKE_SIGNATURE' => FakeGateway::signature($body),
    ], $body)->assertNoContent();
}

/** @return array{CompanyMode, string|null} */
function trialMode(?Company $company = null): array
{
    $fresh = Companies::find(($company ?? test()->company)->id);

    return [$fresh->mode, $fresh->mode_reason];
}

/** Firmy, které příkaz teď projde. */
function trialCandidates(): int
{
    return count(DB::select('select company_id from ended_trial_companies(now() + interval \'10 years\', ?, null, 500)', [TrialEndReason::NAME]));
}

/** @return list<array{string, string|null}> */
function trialSwitches(): array
{
    return array_map(fn (array $event) => [$event['payload']['mode'], $event['payload']['reason']], CompanyActions::events(test()->company, 'company.reduced_mode_switched'));
}

/** @return list<string> */
function trialTexts(?string $userId = null): array
{
    return DB::connection(Connections::OWNER)->table('conversation_entries')->where('company_id', test()->company->id)->where('user_id', $userId ?? test()->owner->id)
        ->orderBy('seq')->pluck('body')->map(fn (string $body) => json_decode($body, true)['text'])->all();
}

it('přesně koncem zkušebního období přejde firma do úsporného režimu, jednou', function () {
    trialRun('2026-11-25 10:29:59');
    expect(trialMode())->toBe([CompanyMode::Trial, null]);

    trialRun('2026-11-25 10:30');
    trialRun('2026-11-25 11:30');

    expect(trialMode())->toBe([CompanyMode::Reduced, 'trial_end'])
        ->and(Companies::find($this->company->id)->previous_mode)->toBe(CompanyMode::Trial)
        ->and(trialSwitches())->toBe([['reduced', 'trial_end']])
        ->and(trialTexts())->toBe([TRIAL_ENDED]);
});

it('firmu v úsporném režimu po tvrdém stropu konec zkušebního období chytí a začátkem měsíce se nevrátí', function () {
    trialAt('2026-11-20 09:00');
    CompanyActions::run($this->company, SwitchReducedMode::enter(HardCapReason::NAME));

    trialRun('2026-11-25 11:00');
    expect(trialMode())->toBe([CompanyMode::Reduced, 'trial_end']);

    trialAt('2026-12-01 09:00');
    $this->artisan('companies:reduced-mode-return')->assertSuccessful();
    expect(trialMode())->toBe([CompanyMode::Reduced, 'trial_end']);

    trialWebhook(FakeGateway::PAID, '2026-12-02 09:00');
    expect(trialMode())->toBe([CompanyMode::Active, null])
        ->and(trialSwitches())->toBe([['reduced', 'hard_cap'], ['reduced', 'trial_end'], ['active', null]]);
});

it('firmu, kterou tvrdý strop vrátil dřív, než příkaz běžel, konec zkušebního období převede taky', function () {
    trialAt('2026-11-20 09:00');
    CompanyActions::run($this->company, SwitchReducedMode::enter(HardCapReason::NAME));
    trialAt('2026-12-01 09:00');
    $this->artisan('companies:reduced-mode-return')->assertSuccessful();
    expect(trialMode())->toBe([CompanyMode::Trial, null]);

    trialRun('2026-12-01 10:00');
    expect(trialMode())->toBe([CompanyMode::Reduced, 'trial_end']);
});

it('po zaplacení je firma platící, další běh ji nevrátí a opakovaný webhook nic nezdvojí', function () {
    trialRun('2026-11-25 11:00');
    trialWebhook(FakeGateway::PAID, '2026-11-26 09:00');
    trialWebhook(FakeGateway::PAID, '2026-11-26 09:00');
    trialRun('2027-02-01 09:00');

    expect(trialMode())->toBe([CompanyMode::Active, null])
        ->and(trialSwitches())->toBe([['reduced', 'trial_end'], ['active', null]])
        ->and(trialTexts())->toBe([TRIAL_ENDED, TRIAL_RESTORED]);
});

it('po platbě po ohlášeném konci zkušebního období to Bára řekne každému členovi jednou, dalším platbám už ne', function (string $moment) {
    $colleague = Companies::user();
    $membership = Companies::addMember($this->company, $colleague, 'member');
    DB::connection(Connections::OWNER)->table('memberships')->where('id', $membership)->update(['address_form' => 'formal']);
    trialRun('2026-11-25 11:00');
    trialWebhook(FakeGateway::PAID, '2026-11-26 09:00', moment: $moment);
    trialWebhook(FakeGateway::PAID, '2026-11-26 10:00', moment: $moment);
    trialWebhook(FakeGateway::PAID, '2026-12-20 09:00', 'pay_2');

    expect(trialTexts())->toBe([TRIAL_ENDED, TRIAL_RESTORED])
        ->and(trialTexts($colleague->id))->toBe([TRIAL_ENDED_FORMAL, str_replace('díky', 'děkuji', TRIAL_RESTORED)]);
})->with(['platba po konci' => '2026-11-26 09:00', 'platba před koncem, webhook až po ohlášení' => '2026-11-25 10:00']);

it('po platbě po konci zkušebního období firmě nad stropem útraty Bára řekne, proč šetří dál', function (bool $capFirst) {
    if ($capFirst) {
        trialAt('2026-11-20 09:00');
        CompanyActions::run($this->company, SwitchReducedMode::enter(HardCapReason::NAME));
    }
    trialRun('2026-11-25 11:00');
    CompanySpends::spentToday($this->company, 300);
    trialWebhook(FakeGateway::PAID, '2026-11-26 09:00');
    expect(trialTexts())->toBe([TRIAL_ENDED, TRIAL_CAPPED]);

    // Další měsíc strop nedrží, opakovaný webhook téže platby ale druhou, jinou větu nepřipíše.
    trialWebhook(FakeGateway::PAID, '2026-12-01 10:00', moment: '2026-11-26 09:00');
    expect(trialTexts())->toBe([TRIAL_ENDED, TRIAL_CAPPED]);
})->with(['strop až po převodu' => false, 'firma v hard_cap už před koncem' => true]);

it('platba před ohlášením konce zkušebního období je beze slova, i nad stropem útraty', function (string $paid, bool $capped) {
    if ($capped) {
        trialAt('2026-11-20 08:00');
        CompanySpends::spentToday($this->company, 300);
        CompanyActions::run($this->company, SwitchReducedMode::enter(HardCapReason::NAME));
    }
    trialWebhook(FakeGateway::PAID, $paid);
    trialRun('2026-11-25 11:00');
    trialWebhook(FakeGateway::PAID, '2026-11-25 12:00', moment: $paid);

    expect(trialMode())->toBe($capped ? [CompanyMode::Reduced, 'hard_cap'] : [CompanyMode::Active, null])
        ->and(trialTexts())->toBe([]);
})->with(['před koncem' => '2026-11-20 09:00', 'po konci, před během příkazu' => '2026-11-25 10:45'])->with(['pod stropem' => false, 'nad stropem' => true]);

it('po ručním návratu provozovatelem je platba beze slova, Bára odpovídala naplno už před ní', function () {
    trialRun('2026-11-25 11:00');
    CompanyActions::run($this->company, SwitchReducedMode::leave(TrialEndReason::NAME));
    trialWebhook(FakeGateway::PAID, '2026-11-26 09:00');

    expect(trialTexts())->toBe([TRIAL_ENDED]);
});

it('firmu bez aktivního člena platba po konci zkušebního období vrátí, i když není komu to říct', function () {
    DB::connection(Connections::OWNER)->table('memberships')->where('company_id', $this->company->id)->delete();
    trialRun('2026-11-25 11:00');
    trialWebhook(FakeGateway::PAID, '2026-11-26 09:00');

    expect(trialMode())->toBe([CompanyMode::Active, null])
        ->and(DB::connection(Connections::OWNER)->table('conversation_entries')->where('company_id', $this->company->id)->count())->toBe(0);
});

it('firma, která zaplatila ještě ve zkušebním období, do úsporného režimu nepřejde, ani když jí zaplacené období skončí', function () {
    trialWebhook(FakeGateway::PAID, '2026-11-20 09:00');
    trialRun('2026-11-25 11:00');
    trialRun('2027-02-01 09:00');

    expect(trialMode())->toBe([CompanyMode::Active, null])
        ->and(trialSwitches())->toBe([])
        ->and(trialTexts())->toBe([]);
});

it('neprošlá platba ve zkušebním období má napřed své lhůty, konec zkušebního období je nezkrátí', function () {
    trialWebhook(FakeGateway::FAILED, '2026-11-25 10:00');
    trialRun('2026-11-25 11:00');
    $this->artisan('subscriptions:unpaid')->assertSuccessful();
    trialRun('2026-12-08 23:00');
    expect(trialMode())->toBe([CompanyMode::Trial, null])
        ->and(trialTexts())->toHaveCount(1)
        ->and(trialTexts()[0])->toContain('od 9. prosince')
        ->and(DB::connection(Connections::OWNER)->table('action_invocations')->where('command_type', EndTrial::class)->count())->toBe(0);

    trialRun('2026-12-09 00:00');
    $this->artisan('subscriptions:unpaid')->assertSuccessful();
    trialRun('2026-12-09 01:00');
    expect(trialMode())->toBe([CompanyMode::Reduced, 'payment_failed'])
        ->and(implode(' ', trialTexts()))->not->toContain('Skončilo zkušební období');
});

it('konec zkušebního období Bára ohlásí i firmě, kterou v úsporném režimu už drží jiný důvod, a hned i v noci', function (string $reason) {
    trialAt('2026-11-20 09:00');
    CompanyActions::run($this->company, SwitchReducedMode::enter($reason));
    DB::connection(Connections::OWNER)->table('subscriptions')->where('id', $this->subscriptionId)->update(['trial_ends_at' => '2026-11-25 02:30+01']);
    trialRun('2026-11-25 03:00');
    trialRun('2026-11-25 04:00');

    expect(trialMode())->toBe([CompanyMode::Reduced, 'trial_end'])
        ->and(trialTexts())->toBe([TRIAL_ENDED]);
})->with(['tvrdý strop' => HardCapReason::NAME, 'účet ke smazání' => AccountDeletionReason::NAME]);

it('nový člen po ručním návratu větu o konci zkušebního období od opakovaného převodu nedostane', function () {
    trialRun('2026-11-25 11:00');
    CompanyActions::run($this->company, SwitchReducedMode::leave(TrialEndReason::NAME));
    $colleague = Companies::user();
    Companies::addMember($this->company, $colleague, 'member');
    trialRun('2026-11-25 12:00');

    expect(trialTexts($colleague->id))->toBe([]);
});

it('souběžné běhy ohlásí jeden konec zkušebního období jednou', function () {
    trialRun('2026-11-25 11:00');
    // Druhý běh, který firmu vybral ještě před převodem, dostane přehraný výsledek a větu zkusí říct znovu.
    $subscription = Subscriptions::of($this->company);
    app(ArrearsNotices::class)->trialEnded($this->company->id, "{$subscription->id}:{$subscription->trial_ends_at->toIso8601ZuluString()}");

    expect(trialTexts())->toBe([TRIAL_ENDED]);
});

it('firma nad tvrdým stropem, které platbu zapíšeme těsně před převodem, o konci zkušebního období neuslyší', function () {
    trialAt('2026-11-20 09:00');
    CompanyActions::run($this->company, SwitchReducedMode::enter(HardCapReason::NAME));
    trialWebhook(FakeGateway::PAID, '2026-11-25 11:00');

    // Běh, který firmu vybral ještě před platbou: převod nic nezmění a věta pro tvrdý strop neplatí.
    expect(CompanyActions::run($this->company, new EndTrial($this->subscriptionId))->data['switched'])->toBeFalse();
    app(ArrearsNotices::class)->trialEnded($this->company->id, $this->subscriptionId);

    expect(trialMode())->toBe([CompanyMode::Reduced, 'hard_cap'])
        ->and(trialTexts())->toBe([]);
});

it('převod a věta platí společně: když větu nejde zapsat, další běh udělá obojí', function () {
    trialAt('2026-11-25 11:00');
    $owner = DB::connection(Connections::OWNER);
    $owner->unprepared("create function test_break_trial_notice() returns trigger language plpgsql as $$ begin raise exception 'test'; end $$;
        create trigger test_break_trial_notice before insert on conversation_entries for each row execute function test_break_trial_notice();");
    try {
        $this->artisan('companies:trial-end')->assertFailed();
    } finally {
        $owner->unprepared('drop trigger test_break_trial_notice on conversation_entries; drop function test_break_trial_notice();');
    }
    expect(trialMode())->toBe([CompanyMode::Trial, null]);

    trialRun('2026-11-25 12:00');
    expect(trialMode())->toBe([CompanyMode::Reduced, 'trial_end'])
        ->and(trialTexts())->toBe([TRIAL_ENDED]);
});

it('firma bez aktivního člena po konci zkušebního období přejde, i když není komu to říct', function () {
    DB::connection(Connections::OWNER)->table('memberships')->where('company_id', $this->company->id)->delete();
    trialRun('2026-11-25 11:00');

    expect(trialMode())->toBe([CompanyMode::Reduced, 'trial_end']);
});

it('neprošlou platbu po převodu Bára řekne hned a jednou, bez termínu a bez dalšího upozornění po lhůtách', function () {
    $colleague = Companies::user();
    $membership = Companies::addMember($this->company, $colleague, 'member');
    DB::connection(Connections::OWNER)->table('memberships')->where('id', $membership)->update(['address_form' => 'formal']);
    trialRun('2026-11-25 11:00');
    trialWebhook(FakeGateway::FAILED, '2026-11-25 12:00');

    // Hned, opakovaný běh, po splatnosti, převod po lhůtách a běh po něm.
    foreach (['2026-11-25 12:00', '2026-11-25 13:00', '2026-12-03 00:00', '2026-12-09 00:00', '2026-12-09 01:00'] as $local) {
        trialUnpaidRun($local);
        expect(trialTexts())->toBe([TRIAL_ENDED, TRIAL_PAYMENT_FAILED]);
    }
    expect(trialTexts($colleague->id))->toBe([TRIAL_ENDED_FORMAL, str_replace('předávám ti je', 'předávám vám je', TRIAL_PAYMENT_FAILED)])
        ->and(trialMode())->toBe([CompanyMode::Reduced, 'payment_failed']);
});

it('větu po převodu dostane i firma, které konec zkušebního období drží za účtem ke smazání', function () {
    trialRun('2026-11-25 11:00');
    CompanyActions::run($this->company, SwitchReducedMode::enter(AccountDeletionReason::NAME));
    trialWebhook(FakeGateway::FAILED, '2026-11-25 12:00');
    trialUnpaidRun('2026-11-25 13:00');
    trialUnpaidRun('2026-12-03 13:00');

    expect(trialMode())->toBe([CompanyMode::Reduced, 'account_deletion'])
        ->and(trialTexts())->toBe([TRIAL_ENDED, TRIAL_PAYMENT_FAILED]);
});

it('po platbě dřív, než Bára neprošlou platbu ohlásí, řekne jen, že platba přišla', function () {
    trialRun('2026-11-25 11:00');
    trialWebhook(FakeGateway::FAILED, '2026-11-25 12:00');
    trialWebhook(FakeGateway::PAID, '2026-11-25 12:30', 'pay_2');
    trialUnpaidRun('2026-11-25 13:00');

    expect(trialMode())->toBe([CompanyMode::Active, null])
        ->and(trialTexts())->toBe([TRIAL_ENDED, TRIAL_RESTORED]);
});

it('upozornění s termínem zůstává firmě, kterou konec zkušebního období nedrží', function (string $reason) {
    trialRun('2026-11-25 11:00');
    CompanyActions::run($this->company, SwitchReducedMode::leave(TrialEndReason::NAME));
    if ($reason !== '') {
        CompanyActions::run($this->company, SwitchReducedMode::enter($reason));
    }
    trialWebhook(FakeGateway::FAILED, '2026-11-25 12:00');
    trialUnpaidRun('2026-11-25 13:00');
    trialUnpaidRun('2026-12-03 13:00');

    expect(trialTexts())->toHaveCount(3)
        ->and(trialTexts()[1])->toContain('do 2. prosince', 'od 9. prosince')
        ->and(trialTexts()[2])->toContain('mělo být do 2. prosince', 'od 9. prosince');
})->with(['ruční návrat' => '', 'tvrdý strop' => HardCapReason::NAME, 'účet ke smazání' => AccountDeletionReason::NAME]);

it('platba po konci zkušebního období ukončí i pozdější nezaplacení, naráz a s jednou větou', function () {
    trialRun('2026-11-25 11:00');
    trialWebhook(FakeGateway::FAILED, '2026-11-25 12:00');
    foreach (['2026-11-25 13:00', '2026-12-09 13:00'] as $local) {
        trialAt($local);
        $this->artisan('subscriptions:unpaid')->assertSuccessful();
    }
    expect(trialMode())->toBe([CompanyMode::Reduced, 'payment_failed'])
        ->and(Companies::find($this->company->id)->held_mode_reasons)->toHaveKey('trial_end');

    trialWebhook(FakeGateway::PAID, '2026-12-10 09:00', 'pay_2');

    expect(trialMode())->toBe([CompanyMode::Active, null])
        ->and(trialSwitches())->toBe([['reduced', 'trial_end'], ['reduced', 'payment_failed'], ['active', null]])
        ->and(trialTexts())->toBe([TRIAL_ENDED, TRIAL_PAYMENT_FAILED, TRIAL_RESTORED]);
});

it('platba před úsporným režimem z nezaplacení vrátí firmu z konce zkušebního období a Bára to po svém upozornění řekne', function () {
    trialRun('2026-11-25 11:00');
    trialWebhook(FakeGateway::FAILED, '2026-11-25 12:00');
    $this->artisan('subscriptions:unpaid')->assertSuccessful();
    trialWebhook(FakeGateway::PAID, '2026-11-26 09:00', 'pay_2');

    expect(trialMode())->toBe([CompanyMode::Active, null])
        ->and(trialTexts())->toBe([TRIAL_ENDED, TRIAL_PAYMENT_FAILED, TRIAL_RESTORED]);
});

it('starší platba ukončí konec zkušebního období, novější neprošlá platba firmu v úsporném režimu drží dál', function () {
    trialRun('2026-11-25 11:00');
    trialWebhook(FakeGateway::FAILED, '2026-11-25 12:00');
    foreach (['2026-11-25 13:00', '2026-12-09 13:00'] as $local) {
        trialAt($local);
        $this->artisan('subscriptions:unpaid')->assertSuccessful();
    }
    trialWebhook(FakeGateway::PAID, '2026-12-10 09:00', 'pay_0', moment: '2026-10-25 10:40');

    expect(trialMode())->toBe([CompanyMode::Reduced, 'payment_failed'])
        ->and(Companies::find($this->company->id)->held_mode_reasons)->toBeNull()
        ->and(trialTexts())->toBe([TRIAL_ENDED, TRIAL_PAYMENT_FAILED]);

    trialWebhook(FakeGateway::PAID, '2026-12-11 09:00', 'pay_2');
    expect(trialMode())->toBe([CompanyMode::Active, null]);
});

it('starší platba, která novější neprošlou platbu nezaplatila, firmu vrátí beze slova a lhůty běží dál', function () {
    trialRun('2026-11-25 11:00');
    trialWebhook(FakeGateway::FAILED, '2026-11-25 12:00');
    trialUnpaidRun('2026-11-25 13:00');
    trialWebhook(FakeGateway::PAID, '2026-11-26 09:00', 'pay_0', moment: '2026-10-25 10:40');

    expect(trialMode())->toBe([CompanyMode::Active, null])
        ->and(Subscriptions::of($this->company)->arrears_notified_at)->not->toBeNull()
        ->and(trialTexts())->toBe([TRIAL_ENDED, TRIAL_PAYMENT_FAILED]);
});

it('platbu, po které firmu drží účet ke smazání, opakovaný webhook po obnovení účtu neohlásí', function () {
    trialAt('2026-11-20 09:00');
    CompanyActions::run($this->company, SwitchReducedMode::enter(AccountDeletionReason::NAME));
    trialRun('2026-11-25 11:00');
    trialWebhook(FakeGateway::FAILED, '2026-11-25 12:00');
    $this->artisan('subscriptions:unpaid')->assertSuccessful();
    trialWebhook(FakeGateway::PAID, '2026-11-26 09:00', 'pay_2');
    expect(trialMode())->toBe([CompanyMode::Reduced, 'account_deletion']);

    CompanyActions::run($this->company, SwitchReducedMode::leave(AccountDeletionReason::NAME));
    trialWebhook(FakeGateway::PAID, '2026-11-26 09:00', 'pay_2');
    expect(trialTexts())->toBe([TRIAL_ENDED, TRIAL_PAYMENT_FAILED]);
});

it('převedenou ani platící firmu příkaz znovu neprochází', function () {
    expect(trialCandidates())->toBe(1);

    trialRun('2026-11-25 11:00');
    expect(trialCandidates())->toBe(0);

    CompanyActions::run($this->company, SwitchReducedMode::enter(AccountDeletionReason::NAME));
    expect(trialMode())->toBe([CompanyMode::Reduced, 'account_deletion'])
        ->and(trialCandidates())->toBe(0);

    trialWebhook(FakeGateway::PAID, '2026-11-26 09:00');
    expect(trialCandidates())->toBe(0);
});

it('účet ke smazání a konec zkušebního období drží firmu každý zvlášť', function () {
    trialAt('2026-11-20 09:00');
    CompanyActions::run($this->company, SwitchReducedMode::enter(AccountDeletionReason::NAME));
    trialRun('2026-11-25 11:00');
    CompanyActions::run($this->company, SwitchReducedMode::leave(AccountDeletionReason::NAME));
    expect(trialMode())->toBe([CompanyMode::Reduced, 'trial_end']);

    // Důvod držený za ukazovaným další běh znovu nepřidá a platba ho odebere, účet ke smazání ale platí dál.
    CompanyActions::run($this->company, SwitchReducedMode::enter(AccountDeletionReason::NAME));
    trialRun('2026-11-25 12:00');
    expect(trialMode())->toBe([CompanyMode::Reduced, 'account_deletion']);
    trialWebhook(FakeGateway::PAID, '2026-11-26 09:00');
    expect(trialMode())->toBe([CompanyMode::Reduced, 'account_deletion']);

    CompanyActions::run($this->company, SwitchReducedMode::leave(AccountDeletionReason::NAME));
    trialWebhook(FakeGateway::PAID, '2026-11-26 09:00');
    expect(trialMode())->toBe([CompanyMode::Active, null])
        ->and(trialTexts())->toBe([TRIAL_ENDED]);
});

it('s vypnutými platbami konec zkušebního období nic nezmění', function () {
    Subscriptions::payments(false);
    trialRun('2026-11-25 11:00');

    expect(trialMode())->toBe([CompanyMode::Trial, null])
        ->and(trialTexts())->toBe([])
        ->and(DB::connection(Connections::OWNER)->table('action_invocations')->where('command_type', EndTrial::class)->count())->toBe(0);
});

it('pilotní firma bez zkušebního období do úsporného režimu nepřejde ani po zapnutí plateb', function () {
    Subscriptions::payments(false);
    $pilot = Companies::create('Novák elektro');
    Subscriptions::start($pilot);
    Subscriptions::payments();
    trialRun('2027-06-01 09:00');

    expect(trialMode($pilot))->toBe([CompanyMode::Active, null]);
});

it('ruční návrat provozovatelem další běh nezruší, prodloužené zkušební období skončí znovu', function () {
    trialRun('2026-11-25 11:00');
    CompanyActions::run($this->company, SwitchReducedMode::leave(TrialEndReason::NAME));
    trialRun('2026-11-25 12:00');
    expect(trialMode())->toBe([CompanyMode::Trial, null])
        ->and(trialTexts())->toBe([TRIAL_ENDED]);

    DB::connection(Connections::OWNER)->table('subscriptions')->where('id', $this->subscriptionId)->update(['trial_ends_at' => '2026-12-10 09:00+01']);
    trialRun('2026-12-10 08:00');
    expect(trialMode())->toBe([CompanyMode::Trial, null]);
    trialRun('2026-12-10 09:00');
    expect(trialMode())->toBe([CompanyMode::Reduced, 'trial_end'])
        ->and(trialTexts())->toBe([TRIAL_ENDED, TRIAL_ENDED]);
});

it('převod ověří konec i platbu znovu pod zámkem', function (string $local, ?string $webhook) {
    if ($webhook !== null) {
        trialWebhook($webhook, '2026-11-25 10:00');
    }
    trialAt($local);

    expect(CompanyActions::run($this->company, new EndTrial($this->subscriptionId))->data['switched'])->toBeFalse()
        ->and(trialMode())->toBe([CompanyMode::Trial, null]);
})->with([
    'před koncem' => ['2026-11-25 10:29:59', null],
    'zaplacená' => ['2026-11-25 11:00', FakeGateway::PAID],
    'neprošlá platba' => ['2026-11-25 11:00', FakeGateway::FAILED],
]);

it('převede všechny dotčené firmy i po dávkách, jiné se netýká a cizí předplatné je 404', function () {
    $converted = [Companies::create('Novák elektro'), Companies::create('Malý malíř')];
    array_walk($converted, fn (Company $company) => Subscriptions::start($company));
    trialAt('2026-11-10 09:00');
    $later = Companies::create('Dvořák obklady');
    $laterSubscriptionId = Subscriptions::start($later)->data['subscription_id'];
    // První v pořadí je firma s běžícími lhůtami: ve výběru zůstává, další dávka ji proto musí přeskočit.
    trialWebhook(FakeGateway::FAILED, '2026-11-25 10:00');
    $batches = 0;
    DB::listen(function (QueryExecuted $query) use (&$batches): void {
        if (str_contains($query->sql, 'ended_trial_companies') && ++$batches > 10) {
            throw new RuntimeException('Dávky se opakují pořád dokola.');
        }
    });

    trialAt('2026-11-25 11:00');
    $this->artisan('companies:trial-end', ['--limit' => 1])->assertSuccessful();

    expect(trialMode())->toBe([CompanyMode::Trial, null])
        ->and(trialMode($converted[0]))->toBe([CompanyMode::Reduced, 'trial_end'])
        ->and(trialMode($converted[1]))->toBe([CompanyMode::Reduced, 'trial_end'])
        ->and(trialMode($later))->toBe([CompanyMode::Trial, null])
        ->and($batches)->toBe(4)
        ->and(fn () => CompanyActions::run($this->company, new EndTrial($laterSubscriptionId)))->toThrow(ModelNotFoundException::class);
});

it('selhání jedné firmy příkaz nahlásí a další firmu převede', function () {
    $second = Companies::create('Novák elektro');
    Subscriptions::start($second);
    trialAt('2026-11-25 11:00');
    $owner = DB::connection(Connections::OWNER);
    $owner->unprepared("create function test_break_trial_end() returns trigger language plpgsql as $$ begin raise exception 'test'; end $$;
        create trigger test_break_trial_end before update on companies for each row when (old.id = '{$this->company->id}') execute function test_break_trial_end();");
    try {
        $this->artisan('companies:trial-end')->assertFailed();
    } finally {
        $owner->unprepared('drop trigger test_break_trial_end on companies; drop function test_break_trial_end();');
    }
    expect(trialMode())->toBe([CompanyMode::Trial, null])
        ->and(trialMode($second))->toBe([CompanyMode::Reduced, 'trial_end']);

    trialRun('2026-11-25 12:00');
    expect(trialMode())->toBe([CompanyMode::Reduced, 'trial_end']);
});

it('souběh platby s převodem nechá firmu mimo úsporný režim v kterémkoli pořadí', function () {
    // Procesy mají skutečný čas: konec zkušebního období posunutý tak, aby v něm už uplynul.
    test()->travelBack();
    $owner = DB::connection(Connections::OWNER);
    $owner->table('subscriptions')->where('id', $this->subscriptionId)->update(['trial_ends_at' => now()->subDay()]);
    $boot = "Illuminate\\Support\\Facades\\DB::statement(\"set application_name = 'trial_end_test'\"); config(['subscriptions.payments_enabled' => true, 'subscriptions.monthly_price' => 49900]);";
    $run = fn (string $action): string => $boot.'$result = $app->make(App\Domain\Actions\Actions::class)->run(App\Domain\Actions\Actor::system($argv[1]), '.$action.'); echo $result->ok() ? "ok" : $result->reason;';
    $arguments = [$this->company->id, $this->subscriptionId];

    $processes = [];
    $owner->beginTransaction();
    try {
        $owner->select('select id from subscriptions where id = ? for no key update', [$this->subscriptionId]);
        $processes[] = AppProcess::start($run('new App\Domain\Subscriptions\Actions\RecordPeriodPayment($argv[2], "fake", "month", 60379, "CZK", now()->toIso8601String())'), $arguments);
        $processes[] = AppProcess::start($run('new App\Domain\Company\ReducedMode\Reasons\TrialEnd\EndTrial($argv[2])'), $arguments);
        AppProcess::waitUntilBlocked('trial_end_test', 2, $processes, seconds: 30);
    } finally {
        $owner->rollBack();
    }
    foreach ($processes as $process) {
        $process->wait();
        expect(trim($process->getOutput()))->toBe('ok', AppProcess::output($process));
    }

    expect(trialMode()[0])->not->toBe(CompanyMode::Reduced)
        ->and(Subscriptions::of($this->company)->last_paid_at)->not->toBeNull();
});

it('platba, která čeká na souběžný převod, po něm řekne, že přišla', function () {
    // Proces má skutečný čas: konec zkušebního období posunutý tak, aby v něm už uplynul.
    test()->travelBack();
    DB::connection(Connections::OWNER)->table('subscriptions')->where('id', $this->subscriptionId)->update(['trial_ends_at' => now()->subDay()]);
    $pay = "Illuminate\\Support\\Facades\\DB::statement(\"set application_name = 'trial_paid_test'\"); config(['subscriptions.payments_enabled' => true, 'subscriptions.monthly_price' => 49900]);".<<<'PHP'
        $payment = new App\Domain\Subscriptions\Actions\RecordPeriodPayment($argv[2], 'fake', 'month', 60379, 'CZK', now()->toIso8601String());
        echo json_encode($app->make(App\Domain\Actions\Actions::class)->run(App\Domain\Actions\Actor::system($argv[1]), $payment)->data['announce']);
        PHP;

    // Transakce převodu drží zámek předplatného, dokud platba nečeká.
    $process = CompanyContext::run($this->company->id, function () use ($pay) {
        expect(CompanyActions::run($this->company, new EndTrial($this->subscriptionId))->data['switched'])->toBeTrue();
        $process = AppProcess::start($pay, [$this->company->id, $this->subscriptionId]);
        AppProcess::waitUntilBlocked('trial_paid_test', 1, [$process], seconds: 30);

        return $process;
    });
    $process->wait();

    expect(trim($process->getOutput()))->toBe('true', AppProcess::output($process))
        ->and(trialMode())->toBe([CompanyMode::Active, null]);
});

it('převod nezapíše řemeslník', function () {
    trialAt('2026-11-25 11:00');

    expect(CompanyActions::run($this->company, new EndTrial($this->subscriptionId), actor: Actor::tradesman($this->company->id, $this->owner->id))->rejectionCode(''))->toBe('system_required');
});

it('plánovač pouští příkaz každou hodinu na jednom serveru', function () {
    $events = array_values(array_filter(app(Schedule::class)->events(), fn (Event $event) => str_contains((string) $event->command, 'companies:trial-end')));

    expect($events)->toHaveCount(1)
        ->and($events[0]->expression)->toBe('0 * * * *')
        ->and($events[0]->onOneServer)->toBeTrue();
});

it('výloha po konci zkušebního období dál přijímá a zákazník dostane potvrzení příjmu bez volání modelu', function () {
    trialRun('2026-11-25 11:00');
    Proposals::registerTestModules();
    Turns::registerTestModules();
    Queue::fake();
    $model = FakeModel::swap([]);
    config(['services.gateway.storefront_url' => 'http://localhost:8080']);
    $this->withCredentials();

    $page = $this->call('GET', "/{$this->company->slug}")->assertOk();
    preg_match('/name="_token" value="([^"]+)"/', $page->content(), $match);
    foreach ($page->headers->getCookies() as $cookie) {
        $this->withUnencryptedCookie($cookie->getName(), (string) $cookie->getValue());
    }
    $this->post("/{$this->company->slug}", ['_token' => $match[1], 'text' => 'Potřebuji opravit dveře.'])->assertStatus(303);
    $roomId = CompanyContext::run($this->company->id, fn () => DB::table('room_messages')->where('body', 'Potřebuji opravit dveře.')->sole()->room_id);
    Turns::run($this->company, $roomId);

    expect($model->prompts())->toBe([])
        ->and(array_map(fn (array $sent) => RecordingOutbound::template($sent['message']), RecordingOutbound::$sent))->toBe([ReceiptConfirmationTemplate::NAME]);
});
