<?php

use App\Domain\Ai\FakeModel;
use App\Domain\Ai\Reply;
use App\Domain\Assistant\Tools\AnswerCard\AnswerCardTool;
use App\Domain\Events\EventConsumers;
use App\Domain\Proposals\Proposal;
use App\Domain\Proposals\ProposalStatus;
use App\Domain\Proposals\SettlementOutcome;
use App\Domain\Proposals\Types\ProposalTypes;
use App\Domain\Proposals\Types\Question\QuestionContents;
use App\Domain\Rooms\Outbound\OutboundMessages;
use App\Domain\Rooms\Outbound\OutboundQueue;
use App\Support\Tenancy\CompanyContext;
use Illuminate\Support\Facades\Queue;
use Tests\Support\Appointments;
use Tests\Support\Assistant\CardOutcomeWaits;
use Tests\Support\Assistant\HoldTurns;
use Tests\Support\Assistant\ReplyTurns;
use Tests\Support\Assistant\TradesmanTurns;
use Tests\Support\Assistant\Turns;
use Tests\Support\CleanDatabase;
use Tests\Support\Outbound;
use Tests\Support\Proposals;

/*
 * Odpověď větou na zbylé obsahy otázek (#1809 část 2, zakladatel 6. 12. 2026: „Ano, všechny karty“): učení, řešení srážky,
 * nepotvrzený termín, strop zpráv a víkendové připomínky. Věta zapíše totéž rozhodnutí jako ťuknutí: stejný příkaz karty
 * a stejný stav. Poznámka zákazníka a předání zůstávají bez věty (`AnswerCardTest`). Přes šev: tah řemeslníka s fake
 * modelem, konzumenti událostí. „Teď“ je pondělí 9. 11. 2026 10:00.
 */

uses(CleanDatabase::class);

afterEach(function () {
    Turns::repairInserts();
    Outbound::resetClock();
});

beforeEach(function () {
    Proposals::registerTestModules();
    CardOutcomeWaits::install();
    TradesmanTurns::install();
    app()->bind(OutboundMessages::class, OutboundQueue::class);
    Queue::fake();
    $this->travelTo(Appointments::at('2026-11-09 10:00'));
    $this->scene = Appointments::scene();
    app(EventConsumers::class)->run();
    $this->company = $this->scene->company;
    $this->room = HoldTurns::room($this->scene);
});

/**
 * Obsah karty a kde čeká, podle druhu obsahu; termíny scény vzniknou až v testu.
 *
 * @return array{0: array<string, mixed>, 1: string, 2: string} obsah, typ subjektu a ID subjektu
 */
function contentsCard(mixed $test, string $kind): array
{
    $held = fn (string $at): string => $test->scene->held($test->scene->customer(), Appointments::slot($at));

    return match ($kind) {
        'learning' => [['kind' => 'learning', 'change' => 'Příště zákazníkům řeknu, že maluješ jen po svých podlahách.', 'rule_kind' => 'free',
            'sentence' => 'Malování neděláme, jen podlahy.', 'scopes' => [['scope_type' => 'company', 'label' => 'celá firma']],
            'evidence' => ['proposals/0193a0f2-0000-7000-8000-000000000001']], 'conversation', $test->scene->workerId],
        'collision_resolution' => [Proposals::collisionResolution($held('2026-11-11 09:00'), $held('2026-11-11 10:00')), 'room', $test->room],
        'appointment_unconfirmed' => (function () use ($test, $held): array {
            // Nepotvrzený termín čeká na zákazníka: řemeslník mu nabídl jiný čas (`TradesmanQuestions`).
            $id = $held('2026-11-11 09:00');
            $test->scene->propose($test->scene->tradesman(), $id, Appointments::slot('2026-11-12 09:00'));

            return [['kind' => 'appointment_unconfirmed', 'appointment_id' => $id, 'version' => $test->scene->load($id)->version], 'appointment', $id];
        })(),
        'initiated_limit' => [['kind' => 'initiated_limit', 'local_date' => '2026-11-09', 'limit' => 3,
            'withdrawal' => ['message_id' => '0193a0f2-0000-7000-8000-000000000002', 'attempt' => 1, 'text' => 'Dobrý den, připomínám zítřek.']], 'room', $test->room],
        'weekend_reminders' => [['kind' => 'weekend_reminders'], 'room', $test->room],
    };
}

/** Karta obsahu `$kind`; vrátí její ID a obsah. */
function contentsRaise(mixed $test, string $kind): array
{
    [$payload, $subjectType, $subject] = contentsCard($test, $kind);

    return [Proposals::id(Proposals::raise($test->company, 'question', $payload, $subject, subjectType: $subjectType)), $payload];
}

/** Příkaz, ke kterému karta po odpovědi vede, stejně jako ho dostane vykonavatel. */
function contentsCommand(mixed $test, string $card): array
{
    $call = CompanyContext::run($test->company->id, fn () => app(ProposalTypes::class)->get('question')->settle(Proposal::query()->findOrFail($card))->command);

    return [$call?->name, $call?->input];
}

/** Řemeslník napíše `$text` aspoň sekundu po vzniku karty a Bára zapíše odpověď `$option` na kartu `$card`. */
function contentsSentence(mixed $test, string $card, string $text, string $said, string $option): FakeModel
{
    $test->travel(1)->seconds();
    $model = TradesmanTurns::ask($test->scene, $text, [Reply::withToolCall(AnswerCardTool::NAME, ['proposal_id' => $card, 'said' => $said, 'answer' => ['option' => $option]], id: 'call_answer'), Reply::withText('Hotovo.')]);
    Turns::drainEvents();

    return $model;
}

it('věta zapíše totéž rozhodnutí jako ťuknutí: stejná možnost, stejný příkaz karty a stejný stav', function (string $kind, string $option, ?string $command, SettlementOutcome $outcome, bool $bySentence) {
    [$card, $payload] = contentsRaise($this, $kind);
    Turns::drainEvents();

    if ($bySentence) {
        $model = contentsSentence($this, $card, 'Jo, udělej to tak.', 'udělej to tak', $option);
        expect(ReplyTurns::results($model)[0][1])->toBeFalse();
    } else {
        Proposals::answer($this->company, $this->scene->workerId, $card, ['option' => $option]);
        Turns::drainEvents();
    }
    $answered = Proposals::load($this->company, $card);
    $tapped = app(QuestionContents::class)->of($payload, 'invalid_payload')->command($payload, ['option' => $option]);

    expect($answered->answer['option'])->toBe($option)
        ->and(contentsCommand($this, $card))->toEqual([$tapped?->name, $tapped?->input])
        ->and($tapped?->name)->toBe($command)
        ->and($answered->status)->toBe(ProposalStatus::Answered)
        ->and($answered->outcome)->toBe($outcome);
})->with([
    'učení: rozsah' => ['learning', 'company', 'agree_rule', SettlementOutcome::Answered],
    'řešení srážky: souhlas' => ['collision_resolution', 'accept', 'confirm_appointment', SettlementOutcome::Answered],
    'nepotvrzený termín: uvolnit' => ['appointment_unconfirmed', 'release', 'release_appointment', SettlementOutcome::Answered],
    // „Přesto poslat“ potřebuje staženou zprávu z provozu (`InitiatedLimitOverrideTest`); zápis odpovědi je pro obě možnosti týž.
    'strop zpráv: neposílat' => ['initiated_limit', 'do_not_send', null, SettlementOutcome::Answered],
    'víkendové připomínky: dovolit' => ['weekend_reminders', 'allow', 'set_weekend_reminders', SettlementOutcome::Answered],
])->with(['ťuknutí' => [false], 'věta' => [true]]);

it('model má u všech pěti obsahů v open_proposals jejich možnosti a vlastní slova', function () {
    $cards = [];
    foreach (['learning', 'collision_resolution', 'appointment_unconfirmed', 'initiated_limit', 'weekend_reminders'] as $kind) {
        $cards[$kind] = contentsRaise($this, $kind)[0];
    }
    Turns::drainEvents();

    $model = TradesmanTurns::ask($this->scene, 'Co na mě čeká?', [Reply::withText('Pět karet.')]);
    [, $data] = explode("\n", $model->prompts()[0]->system, 2);
    $listed = collect(json_decode($data, true, flags: JSON_THROW_ON_ERROR)['conversation']['open_proposals']);

    expect(array_map(fn (string $card) => array_intersect_key($listed->firstWhere('id', $card) ?? [], ['answer_choices' => true, 'answer_own_words' => true]), $cards))->toBe([
        'learning' => ['answer_choices' => [['option' => 'company'], ['option' => 'discard']], 'answer_own_words' => true],
        'collision_resolution' => ['answer_choices' => [['option' => 'accept'], ['option' => 'decline']], 'answer_own_words' => true],
        'appointment_unconfirmed' => ['answer_choices' => [['option' => 'release'], ['option' => 'wait']], 'answer_own_words' => true],
        'initiated_limit' => ['answer_choices' => [['option' => 'send_anyway'], ['option' => 'do_not_send']], 'answer_own_words' => true],
        'weekend_reminders' => ['answer_choices' => [['option' => 'allow'], ['option' => 'keep']], 'answer_own_words' => true],
    ]);
});
