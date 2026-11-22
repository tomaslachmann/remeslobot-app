<?php

use App\Domain\Ai\FakeModel;
use App\Domain\Assistant\AssistantMode;
use App\Domain\Assistant\FollowUp\RunFollowUpTurn;
use App\Domain\Assistant\Internal\TurnRecord;
use App\Domain\Assistant\Modes\Watcher\Cues\AssistantCue;
use App\Domain\Assistant\Modes\Watcher\Cues\CueKind;
use App\Domain\Assistant\RunAssistantTurn;
use App\Domain\Assistant\Sources\Cue\CueSource;
use App\Domain\Company\Company;
use App\Domain\Events\EventLog;
use App\Domain\Jobs\JobCustomerRoom;
use App\Support\Tenancy\CompanyContext;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;
use Tests\Support\Appointments;
use Tests\Support\Assistant\ReplyTurns;
use Tests\Support\Assistant\Turns;
use Tests\Support\CleanDatabase;
use Tests\Support\Companies;
use Tests\Support\CompanyActions;
use Tests\Support\Proposals;

/*
 * Odpověď na předanou otázku od zákazníka probudí myšlení (#1218; návrh #1207 oddíl 2.2 bod 2, U5), šev 3
 * s konzumenty podnětů. Navazující tah zákazníka odpověď předá, ale učit se nesmí; nad místností se proto zamyslí
 * Hlídač. Celou cestu až ke kartě `learning` testuje `LearnCompanyServicesTest`.
 *
 * | Situace | Výsledek |
 * |---|---|
 * | otázka z tahu zákazníka, odpověď se předává | podnět `event` k místnosti a myšlení nad ní (že vznikne i navazující tah zákazníka, hlídá `LearnCompanyServicesTest`) |
 * | poznámka od zákazníka z jeho tahu („Zahodit“) | podnět ne, myšlení ne (odpověď se nepředává) |
 * | oznámení z tahu zákazníka | podnět ne, myšlení ne |
 * | žádost o termín z tahu zákazníka: prosté potvrzení / jiný čas (`propose`) | potvrzení podnět z vyřízení karty nezaloží (odpověď se nepředává), jiný čas ano |
 * | myšlení probuzené odpovědí z tahu zákazníka | podklad `tradesman_words` kontrola nedostane, odpověď předá navazující tah |
 * | myšlení probuzené odpovědí na otázku myšlení | podklad `tradesman_words` dostane (#1281 A3, beze změny) |
 *
 * Konzumenti vidí jen commitnuté události, proto čistá databáze. „Teď“ je pondělí 9. 11. 2026 10:00.
 */

uses(CleanDatabase::class);

afterEach(fn () => Turns::repairInserts());

beforeEach(function () {
    $this->travelTo(Appointments::at('2026-11-09 10:00'));
    Queue::fake([RunAssistantTurn::class, RunFollowUpTurn::class]);
    $this->company = Companies::create('Hájek podlahy');
    $this->room = ReplyTurns::room($this->company);
    $this->tradesman = Proposals::tradesman($this->company);
});

/** Karta `$type` s obsahem `$payload` z tahu `$mode` nad místností, zodpovězená `$answer`; vrátí ID karty. */
function customerAnswered(Company $company, string $room, string $tradesman, AssistantMode $mode, string $type, array $payload, array $answer): string
{
    $card = Proposals::id(Proposals::send($company, Proposals::make($type, $payload, $room, turnId: Turns::finished($company, $mode, $room))));
    Turns::drainEvents();
    expect(Proposals::answer($company, $tradesman, $card, $answer)->ok())->toBeTrue();
    Turns::drainEvents();

    return $card;
}

/** Podnět z vyřízení karty `$card`; `null`, když žádný nevznikl. */
function customerAnswerCue(Company $company, string $card): ?AssistantCue
{
    return CompanyContext::run($company->id, function () use ($card) {
        $seq = DB::table('domain_events')->where('type', 'proposal.settled')->where('aggregate_id', $card)->value('seq');

        return $seq === null ? null : AssistantCue::query()->where('source_ref', app(EventLog::class)->find((int) $seq)->id)->first();
    });
}

/** @return list<array{string, string}> subjekty jobů myslícího tahu */
function customerAnswerThoughts(Company $company): array
{
    return Queue::pushed(RunAssistantTurn::class, fn (RunAssistantTurn $job) => $job->mode === AssistantMode::Watcher && $job->companyId === $company->id)
        ->map(fn (RunAssistantTurn $job) => [$job->subjectType, $job->subjectId])->values()->all();
}

it('odpověď na předanou otázku z tahu zákazníka: podnět nad místností a myšlení nad ní', function () {
    $card = customerAnswered($this->company, $this->room, $this->tradesman, AssistantMode::Customer, 'question', ['kind' => 'text', 'text' => 'Děláte i malování?'], ['text' => 'Jo, ale jen po svých podlahách.']);

    expect(customerAnswerCue($this->company, $card)?->only(['subject_type', 'subject_id', 'kind']))->toBe(['subject_type' => 'room', 'subject_id' => $this->room, 'kind' => CueKind::Event])
        ->and(customerAnswerThoughts($this->company))->toBe([['room', $this->room]]);
});

it('odpověď z tahu zákazníka, která se nepředává, myšlení nebudí', function (string $type, array $payload, array $answer) {
    $card = customerAnswered($this->company, $this->room, $this->tradesman, AssistantMode::Customer, $type, $payload, $answer);

    expect(array_column(array_column(CompanyActions::events($this->company, 'proposal.settled'), 'payload'), 'outcome'))->toBe(['answered'])
        ->and(customerAnswerCue($this->company, $card))->toBeNull()
        ->and(customerAnswerThoughts($this->company))->toBe([]);
})->with([
    'poznámka od zákazníka, Zahodit' => ['question', ['kind' => 'customer_note', 'text' => 'Zvoňte dvakrát, máme psa.'], ['option' => 'discard']],
    'oznámení' => ['notice', ['text' => 'Novák poslal fotky koupelny.'], ['acknowledged' => true]],
]);

it('žádost o termín z tahu zákazníka: prosté potvrzení myšlení nebudí, jiný čas ano', function (string $option, bool $cues) {
    $scene = Appointments::scene($this->company, '602333444', $this->tradesman);
    $room = (string) CompanyContext::run($this->company->id, fn () => JobCustomerRoom::of($scene->jobId));
    $appointment = $scene->held($scene->assistant(), Appointments::slot('2026-11-12 09:00'));
    $version = CompanyContext::run($this->company->id, fn () => $scene->load($appointment)->version);
    $card = customerAnswered($this->company, $room, $this->tradesman, AssistantMode::Customer, 'question', ['kind' => 'appointment_request', 'appointment_id' => $appointment, 'version' => $version], ['option' => $option]);

    expect(array_column(array_column(CompanyActions::events($this->company, 'proposal.settled'), 'payload'), 'outcome'))->toBe(['answered'])
        // Jen podnět z vyřízení karty: potvrzený termín budí myšlení sám (`appointment.agreed`), to je jiný podnět.
        ->and(customerAnswerCue($this->company, $card)?->only(['subject_type', 'subject_id']))->toBe($cues ? ['subject_type' => 'room', 'subject_id' => $room] : null);
})->with([
    'potvrzení' => ['confirm', false],
    'jiný čas' => ['propose', true],
]);

it('podklad slov řemeslníka dostane jen myšlení po odpovědi na otázku myšlení, ne po předané otázce od zákazníka', function (AssistantMode $mode, bool $words) {
    $card = customerAnswered($this->company, $this->room, $this->tradesman, $mode, 'question', ['kind' => 'text', 'text' => 'Kdy můžeš k Novákům?', 'options' => ['zítra', 'v pátek']], ['option' => 'v pátek']);
    $asking = Proposals::load($this->company, $card)->turn_id;
    FakeModel::swap([ReplyTurns::silent()]);
    Turns::run($this->company, $this->room, AssistantMode::Watcher);

    [$cues, $facts] = CompanyContext::run($this->company->id, function () use ($asking): array {
        $turn = TurnRecord::query()->where('subject_id', $this->room)->where('mode', AssistantMode::Watcher)->whereKeyNot($asking)->sole()->turn();

        return [AssistantCue::query()->where('turn_id', $turn->id)->count(), app(CueSource::class)->checkFacts($turn)];
    });

    expect($cues)->toBe(1)
        ->and(array_column($facts, 'kind'))->toBe($words ? ['tradesman_words'] : []);
})->with([
    'otázka myšlení' => [AssistantMode::Watcher, true],
    'předaná otázka od zákazníka' => [AssistantMode::Customer, false],
]);
