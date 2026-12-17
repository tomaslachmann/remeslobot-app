<?php

use App\Domain\Actions\Actions;
use App\Domain\Actions\Actor;
use App\Domain\Assistant\Subjects\Conversation\CardOutcomes;
use App\Domain\Calendar\AppointmentKind;
use App\Domain\Company\Company;
use App\Domain\Proposals\Actions\AnswerCardByAgreement;
use App\Domain\Proposals\Actions\AnswerCardBySentence;
use App\Domain\Proposals\Commands\HoldForCustomer\HoldForCustomerCommand;
use App\Domain\Proposals\ProposalStatus;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Str;
use Tests\Support\ApiContract;
use Tests\Support\Appointments;
use Tests\Support\Assistant\HoldTurns;
use Tests\Support\Assistant\Turns;
use Tests\Support\BusinessRegister\CompanyDetailsApi;
use Tests\Support\Companies;
use Tests\Support\CompanyActions;
use Tests\Support\Proposals;

/*
 * Stopa vyřízené karty (#1811): karta, kterou ten den vyřídil on sám, zmizí z výpisu otevřených, ale den
 * rozhovoru nese jeho odpověď a cestu, kudy přišla (ťuknutí, věta v rozhovoru, dohoda), aby aplikace ukázala
 * po větě i po dohodě stopu, jakou ukáže po ťuknutí. Karta kolegy ani jiný den ji nenese. Stopa nese i výsledek
 * provedení (`outcome`) a doklad, který schválení opravdu vystavilo (`document_id`, #1508; vystavení zkouší
 * `tests/Integration/Conversation/IssuedDocumentTraceTest.php`).
 */

const DECIDED_DAY = '/companies/{company}/conversation/day';

beforeEach(function () {
    // Čas odpovědi bere časová osa místností (skutečné hodiny), ne `travelTo`: den se počítá z nich.
    $this->day = now('Europe/Prague')->toDateString();
    ['token' => $this->token, 'company' => $this->companyId, 'user' => $user] = CompanyDetailsApi::owner($this);
    $this->userId = $user->id;
    $this->firm = Companies::find($this->companyId);
    $this->room = Proposals::room($this->firm);
});

/** @return array<int, array<string, mixed>> */
function decidedOn(mixed $test, ?string $date = null, ?string $token = null): array
{
    $day = $test->withToken($token ?? $test->token)->getJson("/api/companies/{$test->companyId}/conversation/day".($date === null ? '' : "?date={$date}"))->assertOk();
    ApiContract::matches($day, 'GET', DECIDED_DAY);

    return $day->json('decided_proposals');
}

/** Odpověď za něj zapíše Bára větou v rozhovoru ({@see AnswerCardBySentence}): vedle odpovědi se uloží jeho slova a zprávy. */
function answerBySentence(Company $company, string $userId, string $card, array $choice, string $said): void
{
    $result = app(Actions::class)->run(Actor::assistantFor($company->id, $userId), new AnswerCardBySentence($card, $choice, $said, $said), (string) Str::uuid7());
    expect($result->ok())->toBeTrue();
}

it('karta vyřízená ťuknutím nese jeho odpověď a cestu card; otevřená karta ne', function () {
    $tapped = Proposals::question($this->firm, $this->room);
    Proposals::question($this->firm, $this->room);

    expect(Proposals::answer($this->firm, $this->userId, $tapped, ['option' => 'zítra'])->ok())->toBeTrue()
        ->and(decidedOn($this))->toBe([['proposal_id' => $tapped, 'answer' => ['option' => 'zítra'], 'answered_via' => 'card', 'outcome' => null, 'document_id' => null, 'document_kind' => null, 'document_number' => null]]);
});

it('karta vyřízená větou v rozhovoru nese cestu conversation a jeho slova ne', function () {
    $card = Proposals::question($this->firm, $this->room);
    answerBySentence($this->firm, $this->userId, $card, ['option' => 'v pátek'], 'jo, v pátek');

    expect(decidedOn($this))->toBe([['proposal_id' => $card, 'answer' => ['option' => 'v pátek'], 'answered_via' => 'conversation', 'outcome' => null, 'document_id' => null, 'document_kind' => null, 'document_number' => null]]);
});

it('karta schválená dohodou nese cestu agreement a značku dohody v odpovědi ne (review #1860 kolo 2 L3)', function () {
    Queue::fake();
    // Firma vzniklá přes API má výchozí dohody nové firmy (dohoda o termínech „proveď a oznam“).
    $scene = Appointments::scene($this->firm, workerId: $this->userId);
    // Středa příštího týdne v 9: pracovní doba scény je po–pá 8–16, dohody firmy platí od jejího založení.
    $start = now('Europe/Prague')->addWeek()->startOfWeek()->addDays(2)->setTime(9, 0);
    $hold = HoldForCustomerCommand::input($scene->jobId, $scene->workerId, AppointmentKind::Survey, [['starts_at' => $start->toIso8601String(), 'ends_at' => $start->addHour()->toIso8601String()]]);
    $card = Proposals::id(Proposals::raise($this->firm, 'approval', ['text' => 'Podržet středu v 9?', 'command' => ['type' => HoldForCustomerCommand::NAME, 'input' => $hold]], HoldTurns::room($scene)));
    Turns::drainEvents();

    $result = CompanyActions::run($this->firm, new AnswerCardByAgreement($card), actor: Actor::assistantFor($this->firm->id, $this->userId));

    expect($result->ok())->toBeTrue()
        ->and(Proposals::load($this->firm, $card)->status)->toBe(ProposalStatus::Answered)
        ->and(decidedOn($this))->toBe([['proposal_id' => $card, 'answer' => ['decision' => 'approve'], 'answered_via' => 'agreement', 'outcome' => null, 'document_id' => null, 'document_kind' => null, 'document_number' => null]]);
});

it('odpověď dohody se pozná podle značky, ne podle jeho slov', function () {
    expect(CardOutcomes::via(['option' => 'zítra', 'by_agreement' => true]))->toBe('agreement')
        ->and(CardOutcomes::via(['option' => 'zítra', 'message' => 'jo']))->toBe('conversation')
        ->and(CardOutcomes::via(['option' => 'zítra']))->toBe('card');
});

it('karta vyřízená kolegou ve stopě není a stopa patří jen ke dni vyřízení', function () {
    ['token' => $colleagueToken, 'user' => $colleague] = CompanyDetailsApi::owner($this);
    Companies::addMember($this->firm, $colleague, 'member');
    $mine = Proposals::question($this->firm, $this->room);
    $theirs = Proposals::question($this->firm, $this->room);
    Proposals::answer($this->firm, $this->userId, $mine, ['option' => 'zítra']);
    Proposals::answer($this->firm, $colleague->id, $theirs, ['option' => 'v pátek']);

    expect(array_column(decidedOn($this), 'proposal_id'))->toBe([$mine])
        ->and(array_column(decidedOn($this, null, $colleagueToken), 'proposal_id'))->toBe([$theirs]);

    $this->travelTo(now()->addDay());

    expect(decidedOn($this))->toBe([])
        ->and(array_column(decidedOn($this, $this->day), 'proposal_id'))->toBe([$mine]);
});
