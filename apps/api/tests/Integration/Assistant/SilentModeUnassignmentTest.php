<?php

use App\Domain\Ai\FakeModel;
use App\Domain\Assistant\Gate\SilentCustomer\SilentModeQuestion;
use App\Domain\Events\EventConsumers;
use App\Domain\Proposals\Proposal;
use App\Domain\Proposals\ProposalStatus;
use App\Domain\Rooms\RoomCustomer;
use App\Domain\Rooms\RoomMessage;
use App\Support\Tenancy\CompanyContext;
use Tests\Support\Assistant\ReplyTurns;
use Tests\Support\Assistant\RoomReturnScene;
use Tests\Support\Assistant\Turns;
use Tests\Support\CleanDatabase;
use Tests\Support\Outbound;
use Tests\Support\Proposals;
use Tests\Support\Risk\GrantedAreas;

/*
 * Vrácení přiřazení (#692) po odpovědi, kterou zastavil režim „mluvím jen já“ (#1175). Karta k zastavené odpovědi stojí
 * na vrácené zprávě, takže se zavře. Najdou ji dvě cesty: tah, který vrácený vstup vzal (`turn_id`), a otázka stažení
 * podle začátku klíče ({@see SilentModeQuestion::keyPrefix()}, jako „Poslat znovu?“). Test hlídá obě: kartu zavře
 * skutečné vrácení a i dotaz vrácení podle prefixu otázky ji najde. Petr je člověk z původní místnosti, Jana ta, ke
 * které se jeho zpráva omylem přiřadila ({@see RoomReturnScene}).
 */

uses(CleanDatabase::class);

beforeEach(function () {
    Outbound::at('2026-11-03 10:00');
    Proposals::registerTestModules();
    GrantedAreas::install(false);
    RoomReturnScene::build($this);
});

afterEach(function () {
    Turns::repairInserts();
    Outbound::resetClock();
});

it('vrácení přiřazení zavře kartu k odpovědi zastavené režimem a prefix otázky ji najde', function () {
    FakeModel::swap([ReplyTurns::call('Odpověď nad oběma lidmi.'), ReplyTurns::checkPasses()]);
    Turns::run($this->company, $this->jana->roomId);
    Outbound::silent($this->company, (string) CompanyContext::run($this->company->id, fn () => RoomCustomer::of($this->jana->roomId)));
    Outbound::dispatch('2026-11-03 10:02');
    Turns::drainEvents();
    [$card] = RoomReturnScene::cards($this, 'approval');
    $reply = CompanyContext::run($this->company->id, fn () => RoomMessage::query()->where('body', 'Odpověď nad oběma lidmi.')->firstOrFail());
    $prefix = CompanyContext::run($this->company->id, fn () => app(SilentModeQuestion::class)->keyPrefix($reply->id));
    // Týž dotaz, kterým vrácení hledá karty otázek stažení (`RoomUnassignmentSettlement::closeMessageCards`).
    $byPrefix = CompanyContext::run($this->company->id, fn () => Proposal::query()->where('subject_id', $this->jana->roomId)->where('idempotency_key', 'like', "{$prefix}%")->pluck('id')->all());

    RoomReturnScene::undo($this);
    do {
        $processed = app(EventConsumers::class)->run();
    } while ($processed > 0);

    expect($reply->status_reason)->toBe('silent_mode')
        ->and($byPrefix)->toBe([$card->id])
        ->and(RoomReturnScene::cards($this, 'approval')[0]->status)->toBe(ProposalStatus::Withdrawn);
});
