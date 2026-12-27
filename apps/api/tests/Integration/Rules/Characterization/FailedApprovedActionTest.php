<?php

use App\Domain\Ai\FakeModel;
use App\Domain\Ai\Reply;
use App\Domain\Assistant\Internal\TurnRecord;
use App\Domain\Proposals\SettlementOutcome;
use App\Support\Tenancy\CompanyContext;
use Illuminate\Support\Facades\Queue;
use Tests\Support\Appointments;
use Tests\Support\Assistant\TradesmanTurns;
use Tests\Support\Assistant\Turns;
use Tests\Support\CleanDatabase;
use Tests\Support\Proposals;
use Tests\Support\Rules;

/*
 * Charakterizace dnešního chování (#2536, epik #2533; ADR 0051, Převod `alone`, řádek „schválený úkon se nepovedl“):
 * dohoda „ve všem jednej sama“ bez dání vědět (před etapou 2 úroveň `alone`, po ní `act` a zúžené `notify` `log`) neztiší zprávu o tom, že se schválený úkon nepovedl. Bez dohody drží
 * `CardDecisionTurnTest` („schváleno a odmítnuté akcí…“).
 *
 * | Situace | Dnes | Po převodu (etapa 2, #2537) |
 * |---|---|---|
 * | firma „sama“ a „nedávej vědět“ ve všem, řemeslník schválí kartu a úkon se neprovede | karta skončí „neprovedeno“, výsledek s důvodem je v rozhovoru a Bára dostane tah, aby to řekla | stejně (DRŽÍ) |
 */

uses(CleanDatabase::class);

beforeEach(function () {
    Proposals::registerTestModules();
    TradesmanTurns::install();
    $this->travelTo(Appointments::at('2026-11-09 10:00'));
    Queue::fake();
    $this->scene = Appointments::scene();
});

afterEach(fn () => Turns::repairInserts());

// DRŽÍ i po etapě 2 (#2537): neúspěch schváleného úkonu se řekne i tomu, kdo má „ve všem jednej sama“.
it('firma „ve všem jednej sama“ a schválený úkon se nepovedl: výsledek s důvodem je v rozhovoru a Bára dostane tah', function (?string $level) {
    $company = $this->scene->company;
    if ($level !== null) {
        $this->travel(1)->minutes();
        Rules::id(Rules::agree($company, 'autonomy', 'company', null, Rules::COMPOSED, ['level' => $level]));
        // Po převodu (etapa 2, #2537) nese ticho úrovně `alone` zúžená dohoda o komunikaci.
        Rules::agreeInitiatedNotify($company, 'log', null);
    }
    TradesmanTurns::ask($this->scene, 'Přesuň Nováka na středu.', [Reply::withText('Dám ti to ke schválení.')]);
    $turn = CompanyContext::run($company->id, fn () => TurnRecord::query()->sole()->id);
    $card = Proposals::id(Proposals::send($company, Proposals::make('approval', ['text' => 'Přesunout Nováka na středu 9:00?', 'command' => ['type' => 'test_command', 'input' => ['fail' => true]]], Proposals::room($company), subjectType: 'room', turnId: $turn)));
    Turns::drainEvents();
    $idle = FakeModel::swap([Reply::withText('Nic nového.')]);
    TradesmanTurns::run($this->scene);

    Proposals::answer($company, $this->scene->workerId, $card, ['decision' => 'approve']);
    Turns::drainEvents();
    $model = FakeModel::swap([Reply::withText('Přesun se nepovedl.')]);
    TradesmanTurns::run($this->scene);

    expect(Proposals::load($company, $card)->outcome)->toBe(SettlementOutcome::Failed)
        ->and(TradesmanTurns::outcomeAnswer($this->scene))->toBe('Schváleno, ale nešlo to: Testovací příkaz odmítnut.')
        ->and([count($idle->prompts()), count($model->prompts())])->toBe([0, 1])
        ->and(json_encode($model->prompts()[0]->messages, JSON_UNESCAPED_UNICODE))->toContain('Testovací příkaz odmítnut.');
})->with(['„ve všem jednej sama“ a „nedávej vědět“ (dřív `alone`)' => ['act'], 'bez vlastní dohody (srovnání)' => [null]])->group('agreements-kept');
