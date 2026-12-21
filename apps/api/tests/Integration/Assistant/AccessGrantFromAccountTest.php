<?php

use App\Domain\AccessGrants\Actions\GrantAccess;
use App\Domain\Actions\Actor;
use App\Domain\Proposals\SettlementOutcome;
use App\Domain\Proposals\Types\Question\Contents\AccessOffer\AccessOfferContent;
use App\Domain\Proposals\Types\Question\Contents\AccessOffer\OpenAccessOffer;
use App\Support\Tenancy\CompanyContext;
use App\Support\Tenancy\UserContext;
use Tests\Support\Assistant\AccessScene;
use Tests\Support\Assistant\Turns;
use Tests\Support\CleanDatabase;
use Tests\Support\CompanyActions;
use Tests\Support\Proposals;

/*
 * Zapnutí nabídnutého přístupu vypínačem v Účtu (#1636, zakladatel 21. 12. 2026: „zapnutí z Účtu zároveň vyřídí čekající
 * kartu“): server přístup udělí a kartu nabídky vyřídí stejnou odpovědí jako ťuknutí, takže ji provede tentýž příkaz.
 * HTTP šev a izolace firem jsou v `GrantFromAccountTest`.
 *
 * | Situace | Výsledek |
 * |---|---|
 * | Účet, pak výsledek karty | stav „uděleno“, karta vyřízená a provedená (`answered`) |
 * | Účet a ťuknutí na kartu současně (Účet první) | ťuknutí je „už vyřízeno“, stav „uděleno“ |
 * | ťuknutí na kartu a pak Účet | Účet uspěje bez chyby, stav „uděleno“, karta provedená jednou |
 * | stejný požadavek z Účtu znovu | nic se nevyřizuje podruhé |
 */

uses(CleanDatabase::class);

beforeEach(function () {
    AccessScene::install($this);
    // Zapnutí z Účtu tak, jak ho zpracuje server: udělení a pak vyřízení čekající karty.
    $this->fromAccount = function (string $access = 'calendar', string $key = 'k1') {
        $actor = Actor::tradesman($this->company->id, $this->worker);
        CompanyActions::run($this->company, new GrantAccess($access), actor: $actor);
        CompanyContext::run($this->company->id, fn () => UserContext::run($this->worker, fn () => app(OpenAccessOffer::class)->allowed($actor, $access, $key)));
        Turns::drainEvents();
    };
});

afterEach(fn () => Turns::repairInserts());

it('zapnutí z Účtu udělí přístup a kartu vyřídí tak, že příkaz karty proběhne', function () {
    ($this->offer)();

    ($this->fromAccount)();

    expect(($this->state)())->toBe('granted')
        ->and(($this->cards)()[0]['outcome'])->toBe(SettlementOutcome::Answered->value);
});

it('ťuknutí na kartu po zapnutí z Účtu je už vyřízeno a nic nezmění', function () {
    ($this->offer)();
    $card = ($this->cards)()[0]['id'];
    ($this->fromAccount)();

    $tap = Proposals::answer($this->company, $this->worker, $card, ['option' => AccessOfferContent::ALLOW]);
    Turns::drainEvents();

    expect($tap->rejectionCode(''))->toBe('already_decided')
        ->and(($this->state)())->toBe('granted')
        ->and(($this->cards)()[0]['outcome'])->toBe(SettlementOutcome::Answered->value);
});

it('zapnutí z Účtu po ťuknutí na kartu uspěje: karta se nevyřizuje podruhé', function () {
    ($this->offer)();
    ($this->answer)(($this->cards)()[0]['id'], ['option' => AccessOfferContent::ALLOW]);

    ($this->fromAccount)('calendar', 'k2');

    expect(($this->state)())->toBe('granted')
        ->and(($this->cards)())->toHaveCount(1)
        ->and(($this->cards)()[0]['outcome'])->toBe(SettlementOutcome::Answered->value);
});

it('opakované zapnutí z Účtu pod týmž klíčem kartu nevyřizuje podruhé', function () {
    ($this->offer)();

    ($this->fromAccount)();
    ($this->fromAccount)();

    expect(($this->state)())->toBe('granted')
        ->and(($this->cards)()[0]['outcome'])->toBe(SettlementOutcome::Answered->value);
});
