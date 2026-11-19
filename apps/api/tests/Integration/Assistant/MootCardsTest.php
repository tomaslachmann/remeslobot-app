<?php

use App\Domain\Actions\Actions;
use App\Domain\Actions\Actor;
use App\Domain\Company\Company;
use App\Domain\Events\EventConsumers;
use App\Domain\Proposals\Actions\WithdrawProposal;
use App\Domain\Proposals\Proposals as DomainProposals;
use App\Domain\Proposals\ProposalStatus;
use App\Domain\Proposals\Types\Question\DecisionTopic;
use App\Support\Tenancy\CompanyContext;
use Illuminate\Support\Facades\DB;
use Tests\Support\Appointments;
use Tests\Support\Assistant\HoldTurns;
use Tests\Support\CleanDatabase;
use Tests\Support\Companies;
use Tests\Support\Proposals;

/*
 * Karta, které vyřízení jiné karty vzalo smysl, se stáhne (#1181, kritérium 4), šev konzumenta `proposal.settled`:
 *
 * | Situace | Výsledek |
 * |---|---|
 * | řemeslník odpoví na otázku tématu, u subjektu čeká druhá téhož tématu | druhá stažená |
 * | čeká karta jiného tématu, téma `other`, karta v jiné místnosti | zůstanou |
 * | čeká karta termínu (vlastní příkaz) téhož tématu | zůstane |
 * | odpověď se zpracuje podruhé | nic se nezdvojí, stav stejný |
 * | karta tématu se stáhla (třeba vypršelo podržení termínu) | ostatní karty tématu se stáhnou; nahrazená karta a později založená ne |
 *
 * Konzument vidí jen commitnuté události, proto čistá databáze. Test vypršení podržení jede v pondělí 9. 11. 2026 10:00.
 */

uses(CleanDatabase::class);

beforeEach(function () {
    Proposals::registerTestModules();
    // Konzument začíná od nasazení (`StartFrom::Now`): kurzor si založí dřív, než se karty vyřídí.
    app(EventConsumers::class)->run();
});

/** @param array<string, mixed> $payload */
function mootCard(Company $company, string $room, array $payload): string
{
    return Proposals::id(Proposals::raise($company, 'question', $payload, $room));
}

function mootText(string $text, string $topic): array
{
    return ['kind' => 'text', 'text' => $text, DecisionTopic::FIELD => $topic];
}

function mootSettle(Company $company, string $id): void
{
    Proposals::answer($company, Proposals::tradesman($company), $id, ['text' => 'Ano, dám.']);
    Proposals::followUp();
    app(EventConsumers::class)->run();
    app(EventConsumers::class)->run();
}

function mootStatus(Company $company, string $id): ProposalStatus
{
    return Proposals::load($company, $id)->status;
}

it('řemeslník vyřídí otázku tématu: druhá otázka téhož tématu u subjektu se stáhne, ostatní zůstanou', function () {
    $company = Companies::create('Hájek podlahy');
    $room = Proposals::room($company);
    // Otázka, která čekala dřív než vyřízená karta, může patřit k jiné zakázce téhož zákazníka: zůstane.
    $older = mootCard($company, $room, mootText('Dáš slevu na jinou zakázku?', DecisionTopic::DISCOUNT));
    $answered = mootCard($company, $room, mootText('Dáš slevu?', DecisionTopic::DISCOUNT));
    $moot = mootCard($company, $room, mootText('Jakou slevu dáš?', DecisionTopic::DISCOUNT));
    $complaint = mootCard($company, $room, mootText('Přijedeš na reklamaci?', DecisionTopic::COMPLAINT));
    $other = mootCard($company, $room, mootText('Odvezeš kotel?', DecisionTopic::OTHER));
    $elsewhere = mootCard($company, Proposals::room($company, '+420777999888'), mootText('Dáš slevu?', DecisionTopic::DISCOUNT));
    $appointment = mootCard($company, $room, ['kind' => 'appointment_request', 'appointment_id' => '00000000-0000-4000-8000-000000000001', 'version' => 1]);

    mootSettle($company, $answered);

    expect(mootStatus($company, $answered))->toBe(ProposalStatus::Answered)
        ->and(mootStatus($company, $moot))->toBe(ProposalStatus::Withdrawn)
        ->and(array_map(fn (string $id) => mootStatus($company, $id), [$older, $complaint, $other, $elsewhere, $appointment]))->toBe(array_fill(0, 5, ProposalStatus::Pending));
});

it('karta termínu téhož tématu se nestahuje: její termín má vlastní stav a příkaz', function () {
    $company = Companies::create('Hájek podlahy');
    $room = Proposals::room($company);
    $answered = mootCard($company, $room, mootText('Potvrdíš čtvrtek?', DecisionTopic::WORK_DATE));
    $appointment = mootCard($company, $room, ['kind' => 'appointment_request', 'appointment_id' => '00000000-0000-4000-8000-000000000001', 'version' => 1]);
    $moot = mootCard($company, $room, mootText('Máš ten termín volný?', DecisionTopic::WORK_DATE));

    mootSettle($company, $answered);

    expect(mootStatus($company, $appointment))->toBe(ProposalStatus::Pending)
        ->and(mootStatus($company, $moot))->toBe(ProposalStatus::Withdrawn);
});

it('opakované zpracování stažení nezdvojí: karta zůstane stažená, události stažení je jedna', function () {
    $company = Companies::create('Hájek podlahy');
    $room = Proposals::room($company);
    $answered = mootCard($company, $room, mootText('Dáš slevu?', DecisionTopic::DISCOUNT));
    $moot = mootCard($company, $room, mootText('Jakou slevu dáš?', DecisionTopic::DISCOUNT));

    mootSettle($company, $answered);
    app(EventConsumers::class)->run();

    $withdrawn = CompanyContext::run($company->id, fn () => DB::table('domain_events')->where('type', 'proposal.withdrawn')->where('aggregate_id', $moot)->count());
    expect(mootStatus($company, $moot))->toBe(ProposalStatus::Withdrawn)
        ->and($withdrawn)->toBe(1);
});

it('karta tématu se stáhla: ostatní karty téhož tématu se stáhnou taky, nahrazená karta a karta založená později ne', function () {
    $company = Companies::create('Hájek podlahy');
    $room = Proposals::room($company);
    $withdrawn = mootCard($company, $room, mootText('Dáš slevu?', DecisionTopic::DISCOUNT));
    $moot = mootCard($company, $room, mootText('Jakou slevu dáš?', DecisionTopic::DISCOUNT));
    $replaced = mootCard($company, $room, mootText('Zaplatí kartou?', DecisionTopic::COMPLAINT));
    $successor = Proposals::id(app(DomainProposals::class)->supersede(Actor::assistant($company->id), $replaced, Proposals::make('question', mootText('Zaplatí kartou? Spěchá to.', DecisionTopic::COMPLAINT), $room)));
    $sibling = mootCard($company, $room, mootText('Vrátit se k reklamaci?', DecisionTopic::COMPLAINT));

    app(Actions::class)->run(Actor::assistant($company->id), new WithdrawProposal($withdrawn), 'moot-withdraw');
    // Pořadí dává `seq` událostí, ne sekundový čas karty: karta založená ve stejné vteřině po stažení se nestahuje.
    $later = mootCard($company, $room, mootText('A ještě jednou, dáš slevu?', DecisionTopic::DISCOUNT));
    app(EventConsumers::class)->run();
    app(EventConsumers::class)->run();

    expect(mootStatus($company, $moot))->toBe(ProposalStatus::Withdrawn)
        ->and(mootStatus($company, $later))->toBe(ProposalStatus::Pending)
        // Nahrazení zakládá Bára sama: nahrazená karta se stáhla, nástupce a karta tématu čekají dál.
        ->and([mootStatus($company, $successor), mootStatus($company, $sibling)])->toBe([ProposalStatus::Pending, ProposalStatus::Pending]);
});

it('podržení termínu vyprší, karta termínu se stáhne: textové otázky k témuž termínu se stáhnou s ní', function () {
    $this->travelTo(Appointments::at('2026-11-09 10:00'));
    $scene = Appointments::scene();
    $id = $scene->held($scene->customer(), Appointments::slot('2026-11-11 09:00'));
    $room = HoldTurns::room($scene);
    $version = $scene->load($id)->version;
    $older = mootCard($scene->company, $room, mootText('Posunete střechu na pátek?', DecisionTopic::WORK_DATE));
    $card = mootCard($scene->company, $room, ['kind' => 'appointment_request', 'appointment_id' => $id, 'version' => $version]);
    $questions = [
        mootCard($scene->company, $room, mootText('Potvrdit ho mám?', DecisionTopic::WORK_DATE)),
        mootCard($scene->company, $room, mootText('Potvrdit ho mám? Čeká se.', DecisionTopic::WORK_DATE)),
    ];
    $other = mootCard($scene->company, $room, mootText('Dáš slevu?', DecisionTopic::DISCOUNT));

    $this->travelTo($scene->load($id)->hold_expires_at->addMinute());
    Appointments::timers();
    foreach (range(1, 3) as $_) {
        app(EventConsumers::class)->run();
    }

    expect(mootStatus($scene->company, $card))->toBe(ProposalStatus::Withdrawn)
        ->and(array_map(fn (string $question) => mootStatus($scene->company, $question), $questions))->toBe([ProposalStatus::Withdrawn, ProposalStatus::Withdrawn])
        ->and(array_map(fn (string $id) => mootStatus($scene->company, $id), [$other, $older]))->toBe([ProposalStatus::Pending, ProposalStatus::Pending]);
});
