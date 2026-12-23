<?php

use App\Domain\Actions\Actor;
use App\Domain\Subscriptions\Arrears\Notices\Capped\CappedNotice;
use App\Domain\Subscriptions\Actions\RecordArrearsNotice;
use App\Domain\Subscriptions\Actions\RecordFailedPayment;
use App\Domain\Subscriptions\Actions\RestrictUnpaid;
use App\Support\Tenancy\CompanyContext;
use App\Support\Tenancy\Connections;
use Illuminate\Console\Scheduling\Event;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Tests\Support\CleanDatabase;
use Tests\Support\Companies;
use Tests\Support\CompanyActions;
use Tests\Support\CompanySpends;
use Tests\Support\Subscriptions;

/*
 * Hranice neprošlé platby předplatného (#320): kdo ji smí zapsat, co drží databáze a kdo příkaz pouští.
 */

uses(CleanDatabase::class);

beforeEach(function () {
    Subscriptions::payments();
    $this->company = Companies::create('Hájek podlahy');
    $this->subscriptionId = Subscriptions::start($this->company)->data['subscription_id'];
    $this->owner = Companies::user();
    Companies::addMember($this->company, $this->owner);
});

it('věta o stropu po platbě platí jen nad tvrdým stropem útraty', function () {
    $sentence = fn () => CompanyContext::run($this->company->id, fn () => app(CappedNotice::class)->sentence(Companies::find($this->company->id), null));
    expect($sentence())->toBeNull();

    CompanySpends::spentToday($this->company, 300);
    expect($sentence())->not->toBeNull();
});

it('neprošlou platbu ani převod nezapíše řemeslník', function () {
    $actor = Actor::tradesman($this->company->id, $this->owner->id);

    expect(CompanyActions::run($this->company, new RecordFailedPayment($this->subscriptionId, 'fake', '2027-03-01T09:00:00+01:00'), actor: $actor)->rejectionCode(''))->toBe('system_required')
        ->and(CompanyActions::run($this->company, new RecordArrearsNotice($this->subscriptionId), actor: $actor)->rejectionCode(''))->toBe('system_required')
        ->and(CompanyActions::run($this->company, new RestrictUnpaid($this->subscriptionId), actor: $actor)->rejectionCode(''))->toBe('system_required');
});

it('databáze drží okamžik neprošlé platby právě se začátkem lhůt', function () {
    expect(fn () => DB::connection(Connections::OWNER)->table('subscriptions')->where('id', $this->subscriptionId)->update(['unpaid_since' => '2027-03-01 09:00+01']))
        ->toThrow(QueryException::class, 'subscriptions_unpaid_check');
});

it('plánovač pouští příkaz každou hodinu na jednom serveru', function () {
    $events = array_values(array_filter(app(Schedule::class)->events(), fn (Event $event) => str_contains((string) $event->command, 'subscriptions:unpaid')));

    expect($events)->toHaveCount(1)
        ->and($events[0]->expression)->toBe('0 * * * *')
        ->and($events[0]->onOneServer)->toBeTrue();
});
