<?php

use App\Domain\Calendar\AppointmentState;
use App\Domain\Rooms\Outbound\OutboundMessages;
use App\Domain\Rooms\Outbound\OutboundQueue;
use App\Domain\Rules\Kinds\Autonomy\AutonomyKind;
use Illuminate\Support\Facades\Queue;
use Tests\Support\Appointments;
use Tests\Support\Assistant\HoldTurns;
use Tests\Support\Assistant\TradesmanTurns;
use Tests\Support\Assistant\Turns;
use Tests\Support\CleanDatabase;
use Tests\Support\Proposals;
use Tests\Support\Push\TradesmanPhone;
use Tests\Support\Rules;

/*
 * Charakterizace dnešního chování (#2536, epik #2533): oznámení po úkonu z brány („proveď a oznam“), když si zákazník
 * v rozhovoru vybere termín. Brána před etapou 2 úrovně `alone` a `do_and_tell` nerozlišovala: řemeslník dostane oznámení vždy, ať je
 * „sama“ dohoda firmy, člověka, nebo obojí. Bez dohody a s „zeptej se“ drží `AutonomyAgreementsTest` (podržení čeká).
 *
 * Zakladatel 27. 12. 2026 k převodu `alone`: „Ne, úkony z brány oznamovat“ (ADR 0051, Převod `alone`; scénář 50). Dohoda
 * `notify` vzniklá převodem je zúžená na zprávy, které Bára zahájila sama (`initiated_only`), a úkonu z brány se netýká.
 * Etapa 2 proto žádný řádek změnit nesmí.
 *
 * | Firma před etapou 2 | Zákazník před etapou 2 | Před etapou 2 | Po převodu (etapa 2, #2537) |
 * |---|---|---|---|
 * | `do_and_tell` | – | domluveno, oznámení i push | stejně |
 * | `alone` | – | domluveno, oznámení i push | stejně |
 * | `alone` | `do_and_tell` | domluveno, oznámení i push | stejně |
 * | `do_and_tell` | `alone` | domluveno, oznámení i push | stejně |
 * | – | `alone` | domluveno, oznámení i push | stejně |
 *
 * Nezúžená dohoda o komunikaci (`notify` `quiet` nebo `log` pro všechno, co Bára udělá) úkon z brány ztiší: nové v etapě 2.
 */

uses(CleanDatabase::class);

beforeEach(function () {
    TradesmanTurns::install();
    app()->bind(OutboundMessages::class, OutboundQueue::class);
    $this->travelTo(Appointments::at('2026-11-09 10:00'));
    $this->scene = Appointments::scene();
});

afterEach(fn () => HoldTurns::repair());

/** Domluvení termínu, který si zákazník scény vybral v rozhovoru; vrátí telefon řemeslníka. */
function gateNoticeHold(Appointments $scene): TradesmanPhone
{
    return gateNoticeHoldResult($scene)[0];
}

/** @return array{TradesmanPhone, string} telefon řemeslníka a výsledek podržení, jak ho dostal model */
function gateNoticeHoldResult(Appointments $scene): array
{
    Proposals::registerTestModules();
    Turns::registerTestModules();
    Queue::fake();
    $phone = TradesmanPhone::of($scene->company->id, $scene->workerId);

    $result = HoldTurns::turn($scene, HoldTurns::input(Appointments::slot('2026-11-11 09:00'), $scene->jobId));

    return [$phone, $result->text];
}

// DRŽÍ i po etapě 2 (#2537): úkon z brány se oznamuje i při „sama“ (zakladatel 27. 12. 2026). Vstupy jsou dohody po
// převodu: `false` = strana dohodu nemá, `null` = „jednej sama“ bez dohody o komunikaci, jinak k ní zúžené `notify`.
it('zákazník si vybere termín a termíny smí Bára sama: termín je domluvený a řemeslník dostane oznámení, ať zúžená dohoda o komunikaci říká cokoli', function (string|false|null $company, string|false|null $person) {
    foreach (['company' => $company, 'person' => $person] as $scope => $notify) {
        if ($notify !== false) {
            $scopeId = $scope === 'person' ? $this->scene->customerId : null;
            Rules::id(Rules::agree($this->scene->company, AutonomyKind::NAME, $scope, $scopeId, Rules::COMPOSED, ['level' => 'act', 'area' => 'appointments']));
            $notify === null ?: Rules::agreeInitiatedNotify($this->scene->company, $notify, 'appointments', $scope, $scopeId);
        }
    }

    $phone = gateNoticeHold($this->scene);

    expect(HoldTurns::appointments($this->scene)[0]->state)->toBe(AppointmentState::Agreed)
        ->and(Turns::steps($this->scene->company))->toContain('gate_decision:execute_and_notify')
        ->and(HoldTurns::otherProposals($this->scene))->toBe([['notice', 'Domluvila jsem termín středa 11. 11. v 9:00. Když se ti nehodí, napiš mi a zruším ho.']])
        ->and(HoldTurns::questions($this->scene))->not->toContain('appointment_request')
        ->and($phone->buzzed())->toHaveCount(1);
})->with([
    'firma „sama“' => [null, false],
    'firma „sama“ a „nedávej vědět“' => ['log', false],
    'firma „sama“ a „nedávej vědět“, zákazník „sama“ a „dávej vědět“' => ['log', 'alert'],
    'firma „sama“ a „dávej vědět“, zákazník „sama“ a „nedávej vědět“' => ['alert', 'log'],
    'jen zákazník „sama“ a „nedávej vědět“' => [false, 'log'],
])->group('agreements-kept');

// Nové v etapě 2 (#2537): dohoda o komunikaci, která není zúžená na zprávy zahájené Bárou, platí i pro úkon z brány.
it('„o termínech mi nedávej vědět“ nebo „neruš mě“ pro všechno, co Bára udělá: termín je domluvený, telefon mlčí a oznámení je nejvýš v aplikaci', function (string $mode, ?string $area, array $inApp) {
    Rules::id(Rules::agree($this->scene->company, AutonomyKind::NAME, 'company', null, Rules::COMPOSED, ['level' => 'act', 'area' => 'appointments']));
    Rules::id(Rules::agree($this->scene->company, 'notify', 'company', null, Rules::COMPOSED, ['mode' => $mode, ...($area === null ? [] : ['about' => $area])]));

    [$phone, $result] = gateNoticeHoldResult($this->scene);

    expect(HoldTurns::appointments($this->scene)[0]->state)->toBe(AppointmentState::Agreed)
        ->and(Turns::steps($this->scene->company))->toContain('gate_decision:execute_and_notify')
        ->and(array_column(HoldTurns::otherProposals($this->scene), 0))->toBe($inApp)
        // Tah scény končí předáním řemeslníkovi (model v něm zákazníkovi neodpoví); zabzučí jen to, oznámení o termínu ne.
        ->and($phone->buzzed())->toBe(['Čeká na tebe otázka.'])
        // Review kolo 1, S2: Bára se nedozví, že řemeslník dostal zprávu, když se k němu nedostala.
        // Co je v aplikaci, řemeslník dostal; rada pro Báru je na vlastním řádku, ne ve větě o výsledku ani v údajích (#137).
        ->and($result)->toStartWith($inApp === [] ? 'Termín je domluvený. Zákazníkovi napiš, že je domluveno;' : 'Termín je domluvený a řemeslník dostal zprávu. Zákazníkovi napiš, že je domluveno;')
        ->and(str_contains($result, "\nJen pro tebe: řemeslník o tom podle dohody zprávu nedostal, netvrď zákazníkovi, že ano.\n"))->toBe($inApp === []);
})->with([
    '„o termínech mi nedávej vědět“' => ['log', 'appointments', []],
    '„ničím mě neruš“' => ['quiet', null, ['notice']],
]);

it('dohoda o komunikaci v jiné oblasti se úkonu o termínu netýká: oznámení vznikne', function () {
    Rules::id(Rules::agree($this->scene->company, AutonomyKind::NAME, 'company', null, Rules::COMPOSED, ['level' => 'act', 'area' => 'appointments']));
    Rules::id(Rules::agree($this->scene->company, 'notify', 'company', null, Rules::COMPOSED, ['mode' => 'log', 'about' => 'money']));

    [$phone, $result] = gateNoticeHoldResult($this->scene);

    expect(HoldTurns::otherProposals($this->scene))->toHaveCount(1)
        ->and($phone->buzzed())->toHaveCount(1)
        ->and($result)->toStartWith('Termín je domluvený a řemeslník dostal zprávu. Zákazníkovi napiš, že je domluveno;');
});

it('nezúžená „nedávej vědět“ jen u zákazníka ztiší úkon z brány u něj', function () {
    Rules::id(Rules::agree($this->scene->company, AutonomyKind::NAME, 'person', $this->scene->customerId, Rules::COMPOSED, ['level' => 'act', 'area' => 'appointments']));
    Rules::id(Rules::agree($this->scene->company, 'notify', 'person', $this->scene->customerId, Rules::COMPOSED, ['mode' => 'log', 'about' => 'appointments']));

    gateNoticeHold($this->scene);

    expect(HoldTurns::appointments($this->scene)[0]->state)->toBe(AppointmentState::Agreed)
        ->and(HoldTurns::otherProposals($this->scene))->toBe([]);
})->group('agreements-kept');
