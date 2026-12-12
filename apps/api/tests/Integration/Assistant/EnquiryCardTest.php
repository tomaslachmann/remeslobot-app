<?php

use App\Domain\Ai\FakeModel;
use App\Domain\Ai\Reply;
use App\Domain\Assistant\Internal\TurnRounds;
use App\Domain\Assistant\Modes\Customer\EnquiryCard\TurnEnquiryCards;
use App\Domain\Assistant\Tools\EnquiryBrief\Customer\UpdateEnquiryBriefTool;
use App\Domain\Assistant\Tools\OpenEnquiry\OpenEnquiryTool;
use App\Domain\Assistant\TurnFailed;
use App\Domain\Calendar\AppointmentState;
use App\Domain\Jobs\Actions\KeepEnquiryBrief;
use App\Domain\Jobs\Briefs\BriefSide;
use App\Domain\Proposals\Proposal;
use App\Domain\Proposals\ProposalStatus;
use App\Domain\Rooms\Outbound\OutboundMessages;
use App\Domain\Rooms\Outbound\OutboundQueue;
use App\Support\Tenancy\CompanyContext;
use Illuminate\Support\Facades\Queue;
use Tests\Support\ApiContract;
use Tests\Support\Appointments;
use Tests\Support\Assistant\HoldTurns;
use Tests\Support\Assistant\ReplyTurns;
use Tests\Support\Assistant\Turns;
use Tests\Support\BusinessRegister\CompanyDetailsApi;
use Tests\Support\CleanDatabase;
use Tests\Support\Companies;
use Tests\Support\Jobs;
use Tests\Support\Proposals;
use Tests\Support\Risk\GrantedAreas;
use Tests\Support\Rooms;

/*
 * Karta poptávky (#1198, zakladatel 18. 11. 2026: „Jedna karta, doplňuje se (Recommended)“, k obsahu „Ano, pod fakty
 * ze záznamů (Recommended)“): řemeslník se o poptávce z rozhovoru dozví jednou kartou, kterou založí konec tahu
 * zákazníka. Další zprávy ji nezdvojí, výpis pro aplikaci k ní skládá fakta ze záznamů a pod nimi zápis poptávky.
 * Karta termínu ji zastupuje: podržení kartu poptávky stáhne a poptávku nese karta termínu. Přes šev tahu s fake
 * modelem; výpis se ověřuje proti kontraktu.
 */

uses(CleanDatabase::class);

const ENQUIRY_CARD_PHONE = '777123456';

beforeEach(function () {
    Proposals::registerTestModules();
    Turns::registerTestModules();
    app()->bind(OutboundMessages::class, OutboundQueue::class);
    Queue::fake();
    $this->travelTo(Appointments::at('2026-11-09 10:00'));
    GrantedAreas::install(false);
    ['token' => $this->token, 'company' => $companyId, 'user' => $owner] = CompanyDetailsApi::owner($this);
    $this->scene = Appointments::scene(Companies::find($companyId), ENQUIRY_CARD_PHONE, $owner->id);
});

afterEach(fn () => HoldTurns::repair());

/** Tah zákazníka scény se odpověďmi modelu `$replies`; s `$text` mu předchází další zpráva zákazníka. */
function enquiryCardTurn(Appointments $scene, array $replies, ?string $text = null): void
{
    if ($text !== null) {
        Rooms::sms($scene->company, ENQUIRY_CARD_PHONE, $text);
    }
    FakeModel::swap($replies);
    Turns::run($scene->company, HoldTurns::room($scene));
}

/** První tah: model založí poptávku `Oprava podlahy` a zákazníkovi odpoví; vrátí ID zakázky. */
function enquiryCardOpened(Appointments $scene): string
{
    enquiryCardTurn($scene, [
        Reply::withToolCall(OpenEnquiryTool::NAME, ['title' => 'Oprava podlahy', 'separate_job' => false], id: 'call_enquiry'),
        ReplyTurns::call('Kde se bude pracovat?'),
        ReplyTurns::checkPasses(),
    ]);

    return HoldTurns::enquiries($scene)[0]->id;
}

/** Další tah: zákazník chce termín k zakázce `$jobId` (nebo k nové poptávce `Zaměření koupelny`) a Bára ho podrží. */
function enquiryCardHeld(Appointments $scene, ?string $jobId, ?string $text = 'Hodila by se mi středa v devět.'): void
{
    enquiryCardTurn($scene, [
        HoldTurns::call(HoldTurns::input(Appointments::slot('2026-11-11 09:00'), $jobId, $jobId === null ? 'Zaměření koupelny' : null)),
        Reply::withText('Vyřídím.'),
        ReplyTurns::forcedFails(),
    ], $text);
    HoldTurns::consumers();
}

/** Další tah zákazníka, ve kterém Bára jen odpoví. */
function enquiryCardReply(Appointments $scene, string $text): void
{
    enquiryCardTurn($scene, [ReplyTurns::call('Rozumím, dám vědět.', id: 'call_reply_later'), ReplyTurns::checkPasses()], $text);
}

/** Scéna se zakázkou `$jobId` místo zakázky scény, pro termíny přímo přes akce. */
function enquiryCardJobScene(Appointments $scene, string $jobId): Appointments
{
    return new Appointments($scene->company, $scene->workerId, $scene->customerId, $jobId);
}

/** @return list<Proposal> karty poptávky firmy, od nejstarší */
function enquiryCards(Appointments $scene): array
{
    return CompanyContext::run($scene->company->id, fn () => array_values(Proposal::query()->where('idempotency_key', 'like', 'enquiry-card:%')->orderBy('created_at')->get()->all()));
}

/**
 * Výpis návrhů tak, jak ho dostane telefon, ověřený proti kontraktu.
 *
 * @return list<array<string, mixed>>
 */
function enquiryCardList(mixed $test): array
{
    $list = $test->withToken($test->token)->getJson("/api/companies/{$test->scene->company->id}/proposals")->assertOk();
    ApiContract::matches($list, 'GET', '/companies/{company}/proposals');

    return $list->json('proposals');
}

it('nová práce: na konci tahu jedna karta poptávky a výpis ji ukáže s fakty ze záznamů, zatím bez zápisu', function () {
    $scene = HoldTurns::withoutOpenJob($this->scene);

    $jobId = enquiryCardOpened($scene);
    [$card] = enquiryCards($scene);
    $list = enquiryCardList($this);

    expect(enquiryCards($scene))->toHaveCount(1)
        ->and($card->type)->toBe('notice')
        ->and($card->payload)->toEqual(['text' => 'Nová poptávka: Oprava podlahy', 'job_id' => $jobId])
        ->and($card->idempotency_key)->toBe('enquiry-card:'.$jobId)
        ->and($card->turn_id)->toBe(Turns::all($scene->company)[0]->id)
        ->and($card->tool_call_id)->toBeNull()
        ->and(Turns::handoffs($scene->company))->toBe([])
        ->and($list)->toHaveCount(1)
        ->and($list[0])->toHaveKey('customer')
        ->and($list[0]['id'])->toBe($card->id)
        ->and($list[0]['enquiry'])->toBe(['job_id' => $jobId, 'title' => 'Oprava podlahy', 'site' => null, 'brief' => null, 'company_brief' => null]);
});

it('další zpráva kartu nezdvojí a zápis poptávky se na ní doplní na místě', function () {
    $scene = HoldTurns::withoutOpenJob($this->scene);
    $jobId = enquiryCardOpened($scene);
    [$card] = enquiryCards($scene);

    enquiryCardTurn($scene, [
        Reply::withToolCall(UpdateEnquiryBriefTool::NAME, ['job_id' => $jobId, 'about' => 'Vrzající parkety v obýváku, asi 20 m².', 'open' => 'Adresu zákazník ještě neřekl.'], id: 'call_brief'),
        ReplyTurns::call('Děkuji, a kde to je?', id: 'call_reply_second'),
        ReplyTurns::checkPasses(),
    ], 'Je to obývák, asi 20 metrů, parkety vržou.');
    Jobs::run($scene->company, new KeepEnquiryBrief($jobId, 'Zákazník tlačí cenu.', 'Čekáme na dodavatele.', BriefSide::Company));
    $list = enquiryCardList($this);

    expect(enquiryCards($scene))->toHaveCount(1)
        ->and($list)->toHaveCount(1)
        ->and($list[0]['id'])->toBe($card->id)
        ->and($list[0]['enquiry']['brief'])->toBe(['about' => 'Vrzající parkety v obýváku, asi 20 m².', 'open' => 'Adresu zákazník ještě neřekl.'])
        // Firma v aplikaci vidí obě části, každou zvlášť (#1580).
        ->and($list[0]['enquiry']['company_brief'])->toBe(['about' => 'Zákazník tlačí cenu.', 'open' => 'Čekáme na dodavatele.']);
});

it('kartu, kterou řemeslník vyřídil, další tah znovu nezaloží', function () {
    $scene = HoldTurns::withoutOpenJob($this->scene);
    enquiryCardOpened($scene);
    [$card] = enquiryCards($scene);
    Proposals::answer($scene->company, $scene->workerId, $card->id, ['acknowledged' => true]);

    enquiryCardReply($scene, 'A ještě jedna věc k té podlaze.');

    expect(enquiryCards($scene))->toHaveCount(1)
        ->and(enquiryCards($scene)[0]->status)->toBe(ProposalStatus::Answered)
        ->and(enquiryCardList($this))->toHaveCount(1);
});

it('karta poptávky starší než sedm dní z aplikace zestárla: další zpráva zákazníka založí novou', function () {
    $scene = HoldTurns::withoutOpenJob($this->scene);
    enquiryCardOpened($scene);
    $this->travel(8)->days();

    enquiryCardReply($scene, 'Ozývám se ještě jednou kvůli té podlaze.');

    expect(enquiryCards($scene))->toHaveCount(2)
        ->and(enquiryCardList($this))->toHaveCount(1);
});

it('podržení termínu v dalším tahu kartu poptávky stáhne a poptávku nese karta termínu', function () {
    $scene = HoldTurns::withoutOpenJob($this->scene);
    $jobId = enquiryCardOpened($scene);

    enquiryCardHeld($scene, $jobId);
    $list = enquiryCardList($this);

    expect(HoldTurns::appointments($scene)[0]->state)->toBe(AppointmentState::AwaitingTradesman)
        ->and(enquiryCards($scene)[0]->status)->toBe(ProposalStatus::Withdrawn)
        ->and($list)->toHaveCount(1)
        ->and($list[0]['payload']['kind'])->toBe('appointment_request')
        ->and($list[0]['enquiry'])->toBe(['job_id' => $jobId, 'title' => 'Oprava podlahy', 'site' => null, 'brief' => null, 'company_brief' => null]);
});

it('podržení s novou poptávkou kartu poptávky nezaloží: poptávku nese rovnou karta termínu', function () {
    $scene = HoldTurns::withoutOpenJob($this->scene);

    enquiryCardHeld($scene, null, null);
    [$enquiry] = HoldTurns::enquiries($scene);
    $list = enquiryCardList($this);

    expect(enquiryCards($scene))->toBe([])
        ->and(HoldTurns::otherProposals($scene))->toBe([])
        ->and($list)->toHaveCount(1)
        ->and($list[0]['payload']['kind'])->toBe('appointment_request')
        ->and($list[0]['enquiry'])->toMatchArray(['job_id' => $enquiry->id, 'title' => 'Zaměření koupelny']);
});

// #1794: rovnou domluvený termín nové poptávky; kartou poptávky je oznámení z podržení se zakázkou, adresou a kontaktem.
it('s povolenou oblastí: rovnou domluvený termín nové poptávky nese jedno oznámení se zakázkou a další tah kartu nezdvojí', function () {
    $scene = HoldTurns::withoutOpenJob($this->scene);
    GrantedAreas::install(true, onlyFor: $scene->customerId);

    enquiryCardHeld($scene, null, null);
    [$enquiry] = HoldTurns::enquiries($scene);
    // Výpis má vedle oznámení i předání tahu bez odpovědi zákazníkovi (fake model neodpoví); kartou poptávky je jen položka se zakázkou.
    $cards = fn () => array_values(array_filter(enquiryCardList($this), fn (array $item) => isset($item['enquiry'])));
    $list = $cards();
    enquiryCardReply($scene, 'A ještě jedna věc k té koupelně.');

    expect(HoldTurns::appointments($scene)[0]->state)->toBe(AppointmentState::Agreed)
        ->and(enquiryCards($scene))->toBe([])
        ->and(HoldTurns::otherProposals($scene))->toHaveCount(1)
        ->and($list)->toHaveCount(1)
        ->and($list[0]['type'])->toBe('notice')
        ->and($list[0]['payload'])->toMatchArray(['job_id' => $enquiry->id])
        ->and($list[0]['payload']['text'])->toStartWith('Domluvila jsem termín středa 11. 11. v 9:00.')
        ->and($list[0])->toHaveKey('customer')
        ->and($list[0]['enquiry'])->toMatchArray(['job_id' => $enquiry->id, 'title' => 'Zaměření koupelny'])
        ->and($cards())->toHaveCount(1);
});

// Mutace #1797: oznámení z podržení, které čeká na řemeslníka (srážka), zakázku nenese; poptávku nese karta termínu.
it('s povolenou oblastí: podržení nové poptávky, které kvůli srážce čeká, má oznámení bez zakázky a výpis nejvýš jednu poptávku', function () {
    $scene = HoldTurns::withoutOpenJob($this->scene);
    GrantedAreas::install(true, onlyFor: $scene->customerId);
    $other = $scene->otherCustomer();
    $other->held($other->assistant(), Appointments::slot('2026-11-11 09:00'));

    enquiryCardHeld($scene, null, null);
    [$enquiry] = HoldTurns::enquiries($scene);
    $notices = CompanyContext::run($scene->company->id, fn () => Proposal::query()->where('type', 'notice')->get());
    $withEnquiry = array_values(array_filter(enquiryCardList($this), fn (array $item) => isset($item['enquiry'])));

    expect(collect(HoldTurns::appointments($scene))->firstWhere('job_id', $enquiry->id)->state)->toBe(AppointmentState::AwaitingTradesman)
        ->and($notices)->not->toBeEmpty()
        ->and($notices->filter(fn (Proposal $notice) => isset($notice->payload['job_id']))->all())->toBe([])
        ->and(count($withEnquiry))->toBeLessThanOrEqual(1);
});

// Review #1797 B1: hlavní dvoutahový tok; karta poptávky z prvního tahu, rovnou domluvený termín ve druhém.
it('s povolenou oblastí: rovnou domluvený termín stáhne čekající kartu poptávky a řemeslník má jen oznámení se zakázkou', function () {
    $scene = HoldTurns::withoutOpenJob($this->scene);
    $jobId = enquiryCardOpened($scene);
    GrantedAreas::install(true, onlyFor: $scene->customerId);

    enquiryCardHeld($scene, $jobId);
    $list = array_values(array_filter(enquiryCardList($this), fn (array $item) => isset($item['enquiry'])));

    expect(HoldTurns::appointments($scene)[0]->state)->toBe(AppointmentState::Agreed)
        ->and(enquiryCards($scene)[0]->status)->toBe(ProposalStatus::Withdrawn)
        ->and($list)->toHaveCount(1)
        ->and($list[0]['type'])->toBe('notice')
        ->and($list[0]['payload']['text'])->toStartWith('Domluvila jsem termín')
        ->and($list[0]['enquiry'])->toMatchArray(['job_id' => $jobId, 'title' => 'Oprava podlahy']);
});

// Review #1797 S1 (a): oznámení z podržení není karta poptávky, pozdější termín čekající na řemeslníka ho nestáhne.
it('pozdější termín čekající na řemeslníka oznámení o domluveném termínu nestáhne', function () {
    $scene = HoldTurns::withoutOpenJob($this->scene);
    GrantedAreas::install(true, onlyFor: $scene->customerId);
    enquiryCardHeld($scene, null, null);
    [$enquiry] = HoldTurns::enquiries($scene);
    GrantedAreas::install(false);
    $job = enquiryCardJobScene($scene, $enquiry->id);
    $job->held($job->assistant(), Appointments::slot('2026-11-12 09:00'));

    enquiryCardReply($scene, 'A ještě ten druhý den.');
    $notices = CompanyContext::run($scene->company->id, fn () => Proposal::query()->where('type', 'notice')->where('payload->job_id', $enquiry->id)->get());

    expect(collect(HoldTurns::appointments($scene))->pluck('state')->all())->toContain(AppointmentState::AwaitingTradesman)
        ->and($notices)->toHaveCount(1)
        ->and($notices[0]->status)->toBe(ProposalStatus::Pending);
});

// Review #1797 S1 (b): když rovnou domluvený termín zanikne, poptávka dostane s dalším tahem první kartu poptávky.
it('rovnou domluvený termín, který zákazník zrušil, vrátí poptávku s dalším tahem na kartu', function () {
    $scene = HoldTurns::withoutOpenJob($this->scene);
    GrantedAreas::install(true, onlyFor: $scene->customerId);
    enquiryCardHeld($scene, null, null);
    [$enquiry] = HoldTurns::enquiries($scene);
    [$appointment] = HoldTurns::appointments($scene);

    Appointments::ok(enquiryCardJobScene($scene, $enquiry->id)->cancel($scene->customer(), $appointment->id));
    HoldTurns::consumers();
    enquiryCardReply($scene, 'Ten termín nakonec ne, ozvu se.');

    expect(enquiryCards($scene))->toHaveCount(1)
        ->and(enquiryCards($scene)[0]->idempotency_key)->toBe(TurnEnquiryCards::key($enquiry->id))
        ->and(enquiryCards($scene)[0]->status)->toBe(ProposalStatus::Pending);
});

// Review #1797 L1: staré oznámení k zrušenému termínu kartu nestáhne, když další termín domluví řemeslník sám.
it('termín, který po zrušeném domluví řemeslník, kartu poptávky nechá', function () {
    $scene = HoldTurns::withoutOpenJob($this->scene);
    GrantedAreas::install(true, onlyFor: $scene->customerId);
    enquiryCardHeld($scene, null, null);
    [$enquiry] = HoldTurns::enquiries($scene);
    [$appointment] = HoldTurns::appointments($scene);
    $job = enquiryCardJobScene($scene, $enquiry->id);
    Appointments::ok($job->cancel($scene->customer(), $appointment->id));
    HoldTurns::consumers();
    enquiryCardReply($scene, 'Ten termín nakonec ne, ozvu se.');

    $job->agreed(Appointments::slot('2026-11-12 09:00'));
    enquiryCardReply($scene, 'Tak ve čtvrtek.');

    expect(enquiryCards($scene))->toHaveCount(1)
        ->and(enquiryCards($scene)[0]->status)->toBe(ProposalStatus::Pending);
});

/** Termín `$id` zanikne: vyprší lhůta podržení, zákazník ho zruší, nebo ho řemeslník odmítne (review #1254 L8). */
dataset('enquiry card ended holds', [
    'podržení vypršelo' => [function (Appointments $scene, string $id) {
        test()->travelTo(Appointments::at('2026-11-10 12:00'));
        Appointments::timers();
    }],
    'zákazník podržení zrušil' => [fn (Appointments $scene, string $id) => Appointments::ok($scene->cancel($scene->customer(), $id))],
    'řemeslník termín odmítl' => [fn (Appointments $scene, string $id) => Appointments::ok($scene->decline($scene->tradesman(), $id))],
]);

// Review #1254 B1 a L8: karta termínu zastoupí kartu poptávky, ale když termín zanikne, poptávka je dál otevřená a kartu zase má.
it('termín, který zanikl, vrátí poptávku s dalším tahem zákazníka na novou kartu', function (Closure $end) {
    $scene = HoldTurns::withoutOpenJob($this->scene);
    $jobId = enquiryCardOpened($scene);
    enquiryCardHeld($scene, $jobId);
    [$appointment] = HoldTurns::appointments($scene);

    $end(enquiryCardJobScene($scene, $jobId), $appointment->id);
    HoldTurns::consumers();
    enquiryCardReply($scene, 'Ten termín nakonec ne, ozvu se.');
    $cards = enquiryCards($scene);
    // Řemeslník může mít i oznámení o konci termínu; karta termínu ve výpisu už není.
    $list = collect(enquiryCardList($this));

    expect(array_map(fn (Proposal $card) => $card->status, $cards))->toBe([ProposalStatus::Withdrawn, ProposalStatus::Pending])
        ->and($cards[1]->idempotency_key)->toBe("enquiry-card:{$jobId}:1")
        ->and($list->firstWhere('id', $cards[1]->id)['enquiry']['job_id'] ?? null)->toBe($jobId)
        ->and($list->pluck('payload.kind')->filter()->all())->not->toContain('appointment_request');
})->with('enquiry card ended holds');

it('poptávka z podržení, jehož termín zanikl, dostane kartu poprvé s dalším tahem zákazníka', function (Closure $end) {
    $scene = HoldTurns::withoutOpenJob($this->scene);
    enquiryCardHeld($scene, null, null);
    [$enquiry] = HoldTurns::enquiries($scene);
    [$appointment] = HoldTurns::appointments($scene);

    $end(enquiryCardJobScene($scene, $enquiry->id), $appointment->id);
    HoldTurns::consumers();
    enquiryCardReply($scene, 'Ten termín nakonec ne, ozvu se.');
    [$card] = enquiryCards($scene);

    expect(enquiryCards($scene))->toHaveCount(1)
        ->and($card->idempotency_key)->toBe(TurnEnquiryCards::key($enquiry->id))
        ->and(array_column(enquiryCardList($this), 'id'))->toContain($card->id);
})->with('enquiry card ended holds');

// Review #1254 S2: kartu dostane i tah, který skončí zálohou mimo `CustomerMode::finish()`.
it('poptávka v tahu, který skončí na pojistce kol, dostane kartu poptávky vedle předání', function () {
    $scene = HoldTurns::withoutOpenJob($this->scene);
    enquiryCardTurn($scene, [
        Reply::withToolCall(OpenEnquiryTool::NAME, ['title' => 'Oprava podlahy', 'separate_job' => false], id: 'call_enquiry'),
        ...array_map(fn (int $i) => Reply::withToolCall('lookup', ['n' => $i], id: "call_lookup_{$i}"), range(1, TurnRounds::LIMIT - 1)),
    ]);
    [$job] = HoldTurns::enquiries($scene);
    $cards = enquiryCards($scene);

    expect($cards)->toHaveCount(1)
        ->and($cards[0]->idempotency_key)->toBe(TurnEnquiryCards::key($job->id))
        ->and($cards[0]->status)->toBe(ProposalStatus::Pending)
        ->and(Turns::handoffs($scene->company))->toHaveCount(1)
        ->and(array_column(enquiryCardList($this), 'id'))->toContain($cards[0]->id);
});

// Review #1254 L7: kartu stáhne jen termín čekající na řemeslníka; o termínu u zákazníka nebo domluveném už rozhodl.
it('čekající karta zůstane, když termín čeká na zákazníka nebo je domluvený, a nová nevznikne', function (Closure $appoint, AppointmentState $state) {
    $scene = HoldTurns::withoutOpenJob($this->scene);
    $jobId = enquiryCardOpened($scene);
    $id = $appoint(enquiryCardJobScene($scene, $jobId));

    enquiryCardReply($scene, 'Tak jsme domluvení?');

    expect(enquiryCardJobScene($scene, $jobId)->load($id)->state)->toBe($state)
        ->and(enquiryCards($scene))->toHaveCount(1)
        ->and(enquiryCards($scene)[0]->status)->toBe(ProposalStatus::Pending);
})->with([
    'řemeslník nabídl čas' => [fn (Appointments $job) => $job->held($job->tradesman(), Appointments::slot('2026-11-11 09:00')), AppointmentState::AwaitingCustomer],
    'domluvený termín' => [fn (Appointments $job) => $job->agreed(Appointments::slot('2026-11-11 09:00')), AppointmentState::Agreed],
]);

it('pád na konci tahu: obnovený tah kartu poptávky nezdvojí', function () {
    $scene = HoldTurns::withoutOpenJob($this->scene);
    FakeModel::swap([
        Reply::withToolCall(OpenEnquiryTool::NAME, ['title' => 'Oprava podlahy', 'separate_job' => false], id: 'call_enquiry'),
        ReplyTurns::call('Kde se bude pracovat?'),
        ReplyTurns::checkPasses(),
    ]);
    Turns::breakTurnEnd();

    expect(fn () => Turns::run($scene->company, HoldTurns::room($scene)))->toThrow(TurnFailed::class);
    Turns::repairInserts();
    Turns::run($scene->company, HoldTurns::room($scene));

    expect(enquiryCards($scene))->toHaveCount(1)
        ->and(HoldTurns::enquiries($scene))->toHaveCount(1)
        ->and(Turns::all($scene->company)[0]->state)->toBe('done');
});

it('ruční zakázka řemeslníka kartu poptávky nedostane, ani když o ní zákazník píše', function () {
    enquiryCardTurn($this->scene, [ReplyTurns::call('Rozumím.'), ReplyTurns::checkPasses()]);

    expect(enquiryCards($this->scene))->toBe([])
        ->and(enquiryCardList($this))->toBe([]);
});
