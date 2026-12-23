<?php

use App\Domain\Assistant\Approvals\ApprovalStreaks;
use App\Domain\Rules\Actions\EndRule;
use App\Domain\Rules\Kinds\Autonomy\AutonomyKind;
use App\Support\Tenancy\CompanyContext;
use Tests\Support\Actions\RunStatement;
use Tests\Support\Appointments;
use Tests\Support\Assistant\AreaStepCards;
use Tests\Support\Assistant\Dossiers;
use Tests\Support\Assistant\TimeTravel;
use Tests\Support\Assistant\Turns;
use Tests\Support\CleanDatabase;
use Tests\Support\CompanyActions;
use Tests\Support\Proposals;
use Tests\Support\Rules;

/*
 * Řada schválení, o kterou se opírá nabídka vyšší samostatnosti (#264): okraje jedné definice (`ApprovalStreaks`)
 * bez porady. Poradu, nabídku a pojistku nástroje hlídá `BriefingAutonomyOfferTest`.
 *
 * | Situace | Výsledek |
 * |---|---|
 * | 60 karet jiné oblasti (schválených jím i dohodou) po pěti fakturách | řada faktur zůstane: strop je v oblasti zvlášť a karty schválené dohodou do něj nepatří |
 * | stažená karta, její náhrada a pět dalších schválení | řada 5: opravená je jen náhrada, ne karty po ní |
 * | dohoda jen pro jednoho zákazníka nastavená a zrušená | jeho starší schválení se přeskočí, řadu firmy neutne; zamítnutí ji utne dál |
 * | pět schválení o jednom zákazníkovi / rozdělených mezi dva | řada firmy i jeho vlastní / jen řada firmy |
 */

uses(CleanDatabase::class);

beforeEach(function () {
    TimeTravel::to($this, '2026-11-09 18:00:00');
    Proposals::registerTestModules();
    AreaStepCards::register();
    $this->scene = Appointments::scene();
    $this->room = Dossiers::room($this->scene->company, $this->scene->customerId);
    // Řady firmy jako [oblast, rozsah, počet karet].
    $this->streaks = fn (): array => CompanyContext::run($this->scene->company->id,
        fn () => array_map(fn (array $streak) => [$streak['area'], $streak['scope']->name(), count($streak['cards'])], app(ApprovalStreaks::class)->offerable()));
});

afterEach(fn () => Turns::repairInserts());

it('strop šedesáti rozhodnutí je v každé oblasti zvlášť a karty schválené dohodou do něj nepatří', function (bool $byAgreement, array $expected) {
    $company = $this->scene->company;
    AreaStepCards::decided($company, $this->scene->workerId, $this->room, 'money', array_fill(0, 5, 'approve'));
    AreaStepCards::decided($company, $this->scene->workerId, $this->room, 'appointments', array_fill(0, 60, 'approve'));
    if ($byAgreement) {
        CompanyActions::run($company, new RunStatement("update proposals set answer = answer || '{\"by_agreement\": true}' where payload #>> '{command,input,area}' = 'appointments'"));
    }
    expect(($this->streaks)())->toEqualCanonicalizing($expected);
})->with(['termíny schválila dohoda' => [true, [['money', 'company', 5]]], 'termíny schválil sám' => [false, [['money', 'company', 5], ['appointments', 'company', 60]]]]);

it('řada pro jednoho zákazníka se počítá zvlášť: pět schválení rozdělených mezi dva dá jen řadu firmy', function (int $first, array $expected) {
    $company = $this->scene->company;
    AreaStepCards::decided($company, $this->scene->workerId, $this->room, 'money', array_fill(0, $first, 'approve'), $this->scene->customerId);
    if ($first < 5) {
        AreaStepCards::decided($company, $this->scene->workerId, $this->room, 'money', array_fill(0, 5 - $first, 'approve'), $this->scene->otherCustomer()->customerId);
    }

    expect(($this->streaks)())->toEqualCanonicalizing($expected);
})->with(['všech pět o jednom' => [5, [['money', 'company', 5], ['money', 'person', 5]]], 'tři a dvě' => [3, [['money', 'company', 5]]]]);

it('po opravě návrhu není „beze změny“ jen karta, která staženou nahradila, ne karty po ní', function () {
    $company = $this->scene->company;
    AreaStepCards::decided($company, $this->scene->workerId, $this->room, 'money', array_fill(0, 3, 'approve'));
    $fixed = AreaStepCards::raised($company, $this->room, 'money');
    CompanyActions::run($company, new RunStatement("update proposals set status = 'withdrawn', withdrawn_at = ? where id = ?", [now()->toIso8601String(), $fixed]));
    AreaStepCards::decided($company, $this->scene->workerId, $this->room, 'money', ['approve']);

    expect(($this->streaks)())->toBe([]);

    $this->travel(1)->days();
    AreaStepCards::decided($company, $this->scene->workerId, $this->room, 'money', array_fill(0, 5, 'approve'));

    expect(($this->streaks)())->toBe([['money', 'company', 5]]);
});

it('schválení starší než změna dohody jednoho zákazníka řadu firmy neutne, zamítnutí ano', function () {
    $company = $this->scene->company;
    $other = $this->scene->otherCustomer();
    AreaStepCards::decided($company, $this->scene->workerId, $this->room, 'money', array_fill(0, 4, 'approve'), $other->customerId);
    AreaStepCards::decided($company, $this->scene->workerId, $this->room, 'money', ['approve'], $this->scene->customerId);
    AreaStepCards::decided($company, $this->scene->workerId, $this->room, 'money', ['approve'], $other->customerId);
    // Dohoda jen pro zákazníka scény, nastavená a zrušená před víc než měsícem.
    TimeTravel::to($this, '2026-11-10 12:00:00');
    $agreed = Rules::id(Rules::agree($company, AutonomyKind::NAME, 'person', $this->scene->customerId, Rules::COMPOSED, ['level' => AutonomyKind::DO_AND_TELL, 'area' => 'money']));
    $this->travel(1)->minutes();
    CompanyActions::run($company, new EndRule($agreed), actor: $this->scene->tradesman());
    TimeTravel::to($this, '2026-12-15 18:00:00');

    expect(($this->streaks)())->toEqualCanonicalizing([['money', 'company', 5], ['money', 'person', 5]]);

    AreaStepCards::decided($company, $this->scene->workerId, $this->room, 'money', ['decline'], $this->scene->customerId);

    // Řada jen pro druhého zákazníka zůstane: zamítnutí se ho netýká.
    expect(($this->streaks)())->toBe([['money', 'person', 5]]);
});
