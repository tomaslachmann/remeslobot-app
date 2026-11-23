<?php

use App\Domain\Ai\FakeModel;
use App\Domain\Ai\Reply;
use App\Domain\Assistant\AssistantMode;
use App\Domain\Assistant\AssistantTurns;
use App\Domain\Assistant\Modes\Watcher\Cues\Actions\RecordCue;
use App\Domain\Assistant\Modes\Watcher\Cues\AssistantCue;
use App\Domain\Assistant\Modes\Watcher\Cues\CueKind;
use App\Domain\Assistant\RunAssistantTurn;
use App\Domain\Assistant\Tools\AskForDecision\AskForDecisionTool;
use App\Domain\Company\Company;
use App\Domain\Events\EventLog;
use App\Domain\Proposals\Proposal;
use App\Domain\Proposals\TurnOrigins;
use App\Support\Tenancy\CompanyContext;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Str;
use Tests\Support\Appointments;
use Tests\Support\Assistant\ReplyTurns;
use Tests\Support\Assistant\Turns;
use Tests\Support\CleanDatabase;
use Tests\Support\Companies;
use Tests\Support\CompanyActions;
use Tests\Support\Proposals;

/*
 * Odpověď na otázku Hlídače probudí myšlení (#1178; rozhodnutí orchestrátora 17. 11. 2026 v #1158), šev 3
 * s fake modelem a konzumenty podnětů:
 *
 * | Situace | Výsledek |
 * |---|---|
 * | Hlídač se nad zakázkou zeptá, řemeslník odpoví | podnět `event` k zakázce, myšlení nad zakázkou; další myšlení ho vezme a má ve složce znění i odpověď |
 * | odpověď na otázku z myšlení nad místností | podnět k místnosti a myšlení nad ní |
 * | potvrzené oznámení z myšlení | podnět ne, myšlení ne |
 * | odpověď na otázku z tahu zákazníka, která se předává | podnět k místnosti (#1218), myšlení až po navazujícím tahu (`CustomerAnswerCueTest`) |
 * | odpověď na otázku z rozhovoru s řemeslníkem | podnět ne, jen tah v jeho rozhovoru (jedna karta, jedna reakce) |
 * | adaptér `TurnOrigins::fromThinking` | jen tah `watcher`; jiný režim, neznámý tah ani ne-UUID ne |
 *
 * Konzumenti vidí jen commitnuté události, proto čistá databáze. „Teď“ je pondělí 9. 11. 2026 10:00.
 */

uses(CleanDatabase::class);

afterEach(fn () => Turns::repairInserts());

beforeEach(function () {
    $this->travelTo(Appointments::at('2026-11-09 10:00'));
    // Složka myslícího tahu bere 14denní okno od začátku tahu z hodin databáze; bez přibití by odpověď po 14 dnech vypadla.
    Turns::startAt(Appointments::at('2026-11-09 10:00'));
    Proposals::registerTestModules();
    Queue::fake([RunAssistantTurn::class]);
});

/** Podnět z posledního vyřízení karty; `null`, když žádný nevznikl. */
function answerCueOfSettled(Company $company): ?AssistantCue
{
    return CompanyContext::run($company->id, function () {
        $event = app(EventLog::class)->find((int) DB::table('domain_events')->where('type', 'proposal.settled')->max('seq'));

        return AssistantCue::query()->where('source_ref', $event->id)->first();
    });
}

/** @return list<array{string, string}> subjekty jobů myslícího tahu */
function answerCueThoughts(Company $company): array
{
    return Queue::pushed(RunAssistantTurn::class, fn (RunAssistantTurn $job) => $job->mode === AssistantMode::Watcher && $job->companyId === $company->id)
        ->map(fn (RunAssistantTurn $job) => [$job->subjectType, $job->subjectId])->values()->all();
}

it('Hlídač se nad zakázkou zeptá a řemeslník odpoví: podnět k zakázce a další myšlení má odpověď ve složce', function () {
    $scene = Appointments::scene();
    Turns::drainEvents();
    CompanyActions::run($scene->company, new RecordCue('job', $scene->jobId, CueKind::Event, (string) Str::uuid7(), now()->toIso8601ZuluString('microsecond'), '2026-11-09'));
    FakeModel::swap([Reply::withToolCall(AskForDecisionTool::NAME, ['topic_kind' => 'other', 'question' => 'Mám Novákové připomenout fakturu?'], id: 'call_ask'), Reply::withText('Zeptala jsem se.')]);
    app(AssistantTurns::class)->run($scene->company->id, 'job', $scene->jobId, AssistantMode::Watcher);
    Turns::drainEvents();
    $question = CompanyContext::run($scene->company->id, fn () => Proposal::query()->sole());
    $before = count(answerCueThoughts($scene->company));

    expect(Proposals::answer($scene->company, $scene->workerId, $question->id, ['text' => 'Jo, připomeň jí to zítra ráno.'])->ok())->toBeTrue();
    Turns::drainEvents();

    $cue = answerCueOfSettled($scene->company);
    expect($cue?->only(['subject_type', 'subject_id', 'kind']))->toBe(['subject_type' => 'job', 'subject_id' => $scene->jobId, 'kind' => CueKind::Event])
        ->and(array_slice(answerCueThoughts($scene->company), $before))->toBe([['job', $scene->jobId]]);

    $model = FakeModel::swap([ReplyTurns::silent()]);
    app(AssistantTurns::class)->run($scene->company->id, 'job', $scene->jobId, AssistantMode::Watcher);

    $taken = CompanyContext::run($scene->company->id, fn () => $cue?->fresh()?->turn_id);
    $thoughts = CompanyContext::run($scene->company->id, fn () => DB::table('assistant_turns')->where('mode', 'watcher')->pluck('id')->all());
    expect($thoughts)->toHaveCount(2)->toContain($taken)
        ->and($taken)->not->toBe($question->turn_id)
        ->and($model->prompts()[0]->system)->toContain('"settled_cards"')
        ->toContain('Mám Novákové připomenout fakturu?')
        ->toContain('Jo, připomeň jí to zítra ráno.');
});

it('odpověď budí u otázky z myšlení a u předané otázky od zákazníka: oznámení ani rozhovor s řemeslníkem podnět nezaloží', function (AssistantMode $mode, string $type, array $answer, bool $cues, int $conversationTurns, bool $thinksNow) {
    $a = Companies::create('Hájek podlahy');
    $room = Proposals::room($a);
    $user = Proposals::tradesman($a);
    $turn = $mode === AssistantMode::Tradesman ? Turns::finished($a, $mode, $user, 'conversation') : Turns::finished($a, $mode, $room);
    $payload = $type === 'notice' ? ['text' => 'Novák poslal fotky koupelny.'] : ['kind' => 'text', 'text' => 'Kdy můžeš k Novákům?', 'options' => ['zítra', 'v pátek']];
    $card = Proposals::id(Proposals::send($a, Proposals::make($type, $payload, $room, turnId: $turn)));
    Turns::drainEvents();

    expect(Proposals::answer($a, $user, $card, $answer)->ok())->toBeTrue();
    Turns::drainEvents();

    expect(array_column(array_column(CompanyActions::events($a, 'proposal.settled'), 'payload'), 'outcome'))->toBe(['answered'])
        ->and(answerCueOfSettled($a)?->only(['subject_type', 'subject_id', 'kind']))->toBe($cues ? ['subject_type' => 'room', 'subject_id' => $room, 'kind' => CueKind::Event] : null)
        ->and(answerCueThoughts($a))->toBe($thinksNow ? [['room', $room]] : [])
        // Jedna karta, jedna reakce: odpověď z rozhovoru spustí tah tam, kde karta je.
        ->and(Queue::pushed(RunAssistantTurn::class, fn (RunAssistantTurn $job) => $job->subjectType === 'conversation' && $job->subjectId === $user))->toHaveCount($conversationTurns);
})->with([
    'otázka z myšlení nad místností' => [AssistantMode::Watcher, 'question', ['option' => 'v pátek'], true, 0, true],
    'potvrzené oznámení z myšlení' => [AssistantMode::Watcher, 'notice', ['acknowledged' => true], false, 0, false],
    // Předaná otázka budí, ale myšlení počká na navazující tah (stráž `follow_up_pending`, `CustomerAnswerCueTest`).
    'předaná otázka z tahu zákazníka' => [AssistantMode::Customer, 'question', ['text' => 'V pátek po obědě.'], true, 0, false],
    'otázka z rozhovoru s řemeslníkem' => [AssistantMode::Tradesman, 'question', ['option' => 'zítra'], false, 1, false],
]);

it('adaptér pozná myslící tah: jen watcher, jiný režim, neznámý tah ani ne-UUID ne', function () {
    $a = Companies::create('Hájek podlahy');
    $turns = array_map(fn (AssistantMode $mode) => Turns::finished($a, $mode), [AssistantMode::Watcher, AssistantMode::Customer, AssistantMode::Tradesman]);
    $fromThinking = fn (string $turnId) => CompanyContext::run($a->id, fn () => app(TurnOrigins::class)->fromThinking($turnId));

    expect(array_map($fromThinking, [...$turns, (string) Str::uuid7(), 'turn-1']))->toBe([true, false, false, false, false]);
});
