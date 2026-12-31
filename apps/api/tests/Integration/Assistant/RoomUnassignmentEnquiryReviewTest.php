<?php

use App\Domain\Actions\Actor;
use App\Domain\Ai\FakeModel;
use App\Domain\Ai\Reply;
use App\Domain\Ai\ToolCall;
use App\Domain\Appointments\Appointment;
use App\Domain\Assistant\AssistantMode;
use App\Domain\Assistant\AssistantTurn;
use App\Domain\Assistant\Gate\GateVerdict;
use App\Domain\Assistant\Gate\ToolGate;
use App\Domain\Assistant\Script\ScriptContent;
use App\Domain\Assistant\Subjects\Conversation\ConversationTurnSubject;
use App\Domain\Assistant\Tools\CreateAppointment\CreateAppointmentTool;
use App\Domain\Assistant\Tools\EnquiryOfTurn\EnquiryOfTurn;
use App\Domain\Assistant\Tools\JobDetails\JobDetailsTool;
use App\Domain\Assistant\Tools\JobsUnderReview;
use App\Domain\Assistant\Tools\ListJobs\ListJobsTool;
use App\Domain\Assistant\Tools\OpenEnquiry\OpenEnquiryTool;
use App\Domain\Assistant\Tools\Remember\RememberTool;
use App\Domain\Assistant\Tools\ReplyCustomer\Claims\Appointment\AppointmentClaim;
use App\Domain\Assistant\Tools\SaveJobAddress\SaveJobAddressTool;
use App\Domain\Assistant\Tools\ToolOutcome;
use App\Domain\Assistant\Tools\ToolRun;
use App\Domain\Calendar\Actions\SetCalendarSettings;
use App\Domain\Events\EventConsumers;
use App\Domain\Proposals\Proposal;
use App\Domain\Proposals\Proposals as DomainProposals;
use App\Domain\Proposals\ProposalStatus;
use App\Domain\Proposals\Subjects\Room\RoomSubject;
use App\Domain\Proposals\TurnKey;
use App\Domain\Rooms\ReturnedAssignment;
use App\Support\Database\TransactionLock;
use App\Support\Tenancy\CompanyContext;
use App\Support\Tenancy\Connections;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\Support\Appointments;
use Tests\Support\AppProcess;
use Tests\Support\Assistant\AddressTurns;
use Tests\Support\Assistant\BlindFake\BlindFake;
use Tests\Support\Assistant\CountingGate;
use Tests\Support\Assistant\HoldTurns;
use Tests\Support\Assistant\RecordingDecision;
use Tests\Support\Assistant\ReplyTurns;
use Tests\Support\Assistant\RoomReturnScene;
use Tests\Support\Assistant\Turns;
use Tests\Support\CleanDatabase;
use Tests\Support\CompanyActions;
use Tests\Support\Memories;
use Tests\Support\People;
use Tests\Support\Proposals;
use Tests\Support\Risk\GrantedAreas;
use Tests\Support\Rooms;

/*
 * Poptávka založená ve smíšeném tahu po vrácení přiřazení (rozhodnutí zakladatele 14. 11. 2026, #738,
 * doslova „Ukázat ke kontrole (Recommended)“): poptávka zůstane, řemeslník dostane kartu „tahle poptávka
 * vznikla ze zprávy jiného člověka, zkontroluj“ a Bára na ni do rozhodnutí nenaváže.
 *  1. Tah nad zprávami Jany i Petra založil poptávku: po vrácení zůstane Janě a řemeslník dostane kartu.
 *  2. Dokud karta čeká, Bára poptávku u Jany nevidí ani nepoužije (seznam, stav, adresa).
 *  3. Po rozhodnutí řemeslníka („beru na vědomí“) na ni Bára zase naváže.
 *  4. Poptávka z tahu jen nad Janinou zprávou ke kontrole nejde.
 *  5. Opakované zpracování vrácení kartu nezdvojí, ani po rozhodnutí.
 *  6. Totéž platí pro poptávku, kterou založilo uložení adresy nebo podržení termínu.
 *  7. Hranice platí jen u zákazníka: řemeslník k zakázce ke kontrole dál ukládá paměť, zákazník ji neslyší.
 *  8. Tah, který vrácení předběhlo, poptávku po jeho zpracování nezaloží (souběh).
 *  9. Zakázka, kterou řemeslník dal jinému člověku, kartu nedostane.
 * 10. Termín zakázky ke kontrole Báře oporu tvrzení nedá.
 * Petr je člověk z původní místnosti, Jana ta, ke které se jeho zpráva omylem přiřadila.
 */
uses(CleanDatabase::class);

afterEach(fn () => Turns::repairInserts());

/** Tah nad Janinou místností, ve kterém model zavolá `$tool` se vstupem `$input`. */
function reviewTurn(mixed $test, string $tool, array $input): void
{
    FakeModel::swap([Reply::withToolCall($tool, $input, id: 'call_mixed'), Reply::withText('Vyřídím.'), ReplyTurns::forcedFails()]);
    Turns::run($test->company, $test->jana->roomId);
}

/** Vrácení přiřazení Petra a zpracování události. */
function reviewUndo(mixed $test): void
{
    RoomReturnScene::undo($test);
    app(EventConsumers::class)->run();
}

/** @return list<array<string, mixed>> zakázky firmy od nejstarší */
function reviewJobs(mixed $test): array
{
    return CompanyContext::run($test->company->id, fn () => DB::table('jobs')->orderBy('created_at')->orderBy('id')->get(['id', 'customer_person_id', 'title', 'status'])->map(fn (object $job) => (array) $job)->all());
}

/** @return list<Proposal> karty ke kontrole poptávky */
function reviewCards(mixed $test): array
{
    return array_values(array_filter(RoomReturnScene::cards($test, 'notice'), fn (Proposal $card) => str_starts_with($card->idempotency_key, 'job.review:')));
}

/** Janina další zpráva a tah, ve kterém model zavolá čtecí nástroj; vrátí výstup volání. */
function reviewRead(mixed $test, string $tool, array $input = []): ToolOutcome
{
    Rooms::sms($test->company, '+420731000111', 'Jak to vypadá?');
    FakeModel::swap([Reply::withToolCall($tool, $input, id: 'call_read'), Reply::withText('Předám to.'), ReplyTurns::forcedFails()]);
    Turns::run($test->company, $test->jana->roomId);

    return RecordingDecision::output('call_read');
}

/** @return list<string> ID zakázek, které Bára u Jany vidí v `list_jobs` */
function reviewVisible(mixed $test): array
{
    $outcome = reviewRead($test, ListJobsTool::NAME);

    return array_column(json_decode($outcome->text, true, flags: JSON_THROW_ON_ERROR)['body']['jobs'], 'id');
}

it('případ 1 a 2: poptávka ze smíšeného tahu zůstane Janě, řemeslník dostane kartu a Bára ji do rozhodnutí nevidí', function () {
    RoomReturnScene::build($this);
    reviewTurn($this, OpenEnquiryTool::NAME, ['title' => 'Výměna kotle', 'separate_job' => false]);
    reviewUndo($this);

    $jobs = reviewJobs($this);
    $cards = reviewCards($this);
    expect($jobs)->toHaveCount(1)
        ->and($jobs[0])->toMatchArray(['customer_person_id' => $this->person, 'title' => 'Výměna kotle', 'status' => 'enquiry'])
        ->and($cards)->toHaveCount(1)
        ->and($cards[0]->status)->toBe(ProposalStatus::Pending)
        ->and($cards[0]->subject_type)->toBe(RoomSubject::NAME)
        ->and($cards[0]->subject_id)->toBe($this->jana->roomId)
        ->and($cards[0]->idempotency_key)->toBe(JobsUnderReview::key($jobs[0]['id']))
        ->and($cards[0]->payload['text'])->toBe('Tahle poptávka vznikla ze zprávy jiného člověka, zkontroluj: Výměna kotle');

    expect(reviewVisible($this))->toBe([]);
    BlindFake::knows($jobs[0]['id'], 'poptávka ke kontrole je Báře do rozhodnutí skrytá: test její id posílá schválně, aby ověřil, že ji detail nevydá');
    $status = reviewRead($this, JobDetailsTool::NAME, ['job_id' => $jobs[0]['id']]);
    expect($status->isError)->toBeTrue()
        ->and($status->text)->toBe(JobDetailsTool::NOT_FOUND);
});

it('případ 2: uložení adresy bez job_id poptávku ke kontrole nevezme', function () {
    RoomReturnScene::build($this);
    reviewTurn($this, OpenEnquiryTool::NAME, ['title' => 'Výměna kotle', 'separate_job' => false]);
    reviewUndo($this);
    [$held] = reviewJobs($this);

    Rooms::sms($this->company, '+420731000111', 'Adresa je Dlouhá 12, Kolín.');
    AddressTurns::turn($this->company, $this->jana->roomId, ['address' => AddressTurns::TEXT, 'title' => 'Oprava kohoutku']);
    $jobs = reviewJobs($this);

    expect($jobs)->toHaveCount(2)
        ->and(CompanyContext::run($this->company->id, fn () => DB::table('jobs')->where('id', $held['id'])->value('job_site_address')))->toBeNull();
});

it('případ 3: po „beru na vědomí“ Bára na poptávku zase naváže', function () {
    RoomReturnScene::build($this);
    reviewTurn($this, OpenEnquiryTool::NAME, ['title' => 'Výměna kotle', 'separate_job' => false]);
    reviewUndo($this);
    [$card] = reviewCards($this);

    expect(Proposals::answer($this->company, $this->owner->id, $card->id, ['acknowledged' => true])->ok())->toBeTrue()
        ->and(reviewVisible($this))->toBe([reviewJobs($this)[0]['id']]);
});

it('případ 4: poptávka z tahu jen nad Janinou zprávou ke kontrole nejde', function () {
    RoomReturnScene::meet($this);
    reviewTurn($this, OpenEnquiryTool::NAME, ['title' => 'Oprava kohoutku', 'separate_job' => false]);
    RoomReturnScene::assign($this);
    RoomReturnScene::petrWrites($this);
    reviewUndo($this);

    expect(reviewJobs($this))->toHaveCount(1)
        ->and(reviewCards($this))->toBe([])
        ->and(reviewVisible($this))->toBe([reviewJobs($this)[0]['id']]);
});

it('případ 5: opakované zpracování vrácení kartu nezdvojí, ani když ji řemeslník už rozhodl', function () {
    RoomReturnScene::build($this);
    reviewTurn($this, OpenEnquiryTool::NAME, ['title' => 'Výměna kotle', 'separate_job' => false]);
    reviewUndo($this);
    RoomReturnScene::replay($this);
    [$card] = reviewCards($this);
    Proposals::answer($this->company, $this->owner->id, $card->id, ['acknowledged' => true]);
    DB::connection(Connections::OWNER)->table('jobs')->where('company_id', $this->company->id)->update(['title' => 'Výměna kotle u Jany']);
    RoomReturnScene::replay($this);

    expect(reviewCards($this))->toHaveCount(1);
});

it('případ 6: poptávku, kterou založilo uložení adresy ve smíšeném tahu, ukáže řemeslníkovi ke kontrole stejně', function () {
    RoomReturnScene::build($this);
    AddressTurns::offerKolin();
    reviewTurn($this, SaveJobAddressTool::NAME, ['address' => AddressTurns::TEXT, 'title' => 'Oprava kohoutku']);
    reviewUndo($this);

    $jobs = reviewJobs($this);
    $cards = reviewCards($this);
    expect($jobs)->toHaveCount(1)
        ->and($cards)->toHaveCount(1)
        ->and($cards[0]->idempotency_key)->toBe(JobsUnderReview::key($jobs[0]['id']))
        ->and($cards[0]->payload['text'])->toContain('Oprava kohoutku')
        ->and(reviewVisible($this))->toBe([]);
});

it('případ 2: uložení adresy s job_id poptávky ke kontrole adresu neuloží a Bára se dozví, že zakázka není otevřená', function () {
    RoomReturnScene::build($this);
    reviewTurn($this, OpenEnquiryTool::NAME, ['title' => 'Výměna kotle', 'separate_job' => false]);
    reviewUndo($this);
    [$held] = reviewJobs($this);

    Rooms::sms($this->company, '+420731000111', 'Adresa je Dlouhá 12, Kolín.');
    BlindFake::knows($held['id'], 'poptávka ke kontrole je Báře do rozhodnutí skrytá: test její id posílá schválně, aby ověřil, že adresu neuloží');
    [$outcome] = AddressTurns::turn($this->company, $this->jana->roomId, ['address' => AddressTurns::TEXT, 'job_id' => $held['id']]);

    expect($outcome->text)->toBe(EnquiryOfTurn::NOT_OPEN_JOB)
        ->and(CompanyContext::run($this->company->id, fn () => DB::table('jobs')->where('id', $held['id'])->value('job_site_address')))->toBeNull();
});

it('případ 3: stažená karta kontrolu taky končí a Bára poptávku zase vidí', function () {
    RoomReturnScene::build($this);
    reviewTurn($this, OpenEnquiryTool::NAME, ['title' => 'Výměna kotle', 'separate_job' => false]);
    reviewUndo($this);
    [$card] = reviewCards($this);

    expect(app(DomainProposals::class)->withdraw(Actor::assistant($this->company->id), $card->id, (string) Str::uuid7())->ok())->toBeTrue()
        ->and(reviewVisible($this))->toBe([reviewJobs($this)[0]['id']]);
});

it('případ 1: dvě poptávky v jednom smíšeném tahu dostanou každá svou kartu', function () {
    RoomReturnScene::build($this);
    FakeModel::swap([
        Reply::withToolCall(OpenEnquiryTool::NAME, ['title' => 'Výměna kotle', 'separate_job' => false], id: 'call_first'),
        Reply::withToolCall(OpenEnquiryTool::NAME, ['title' => 'Oprava kohoutku', 'separate_job' => true], id: 'call_second'),
        Reply::withText('Vyřídím.'),
        ReplyTurns::forcedFails(),
    ]);
    Turns::run($this->company, $this->jana->roomId);
    reviewUndo($this);

    expect(array_map(fn (Proposal $card) => $card->payload['text'], reviewCards($this)))->toEqualCanonicalizing([
        'Tahle poptávka vznikla ze zprávy jiného člověka, zkontroluj: Výměna kotle',
        'Tahle poptávka vznikla ze zprávy jiného člověka, zkontroluj: Oprava kohoutku',
    ])
        ->and(reviewVisible($this))->toBe([]);
});

it('případ 6: poptávku, kterou ve smíšeném tahu založilo podržení termínu, ukáže řemeslníkovi ke kontrole', function () {
    $this->travelTo(Appointments::at('2026-11-09 10:00'));
    RoomReturnScene::build($this);
    // Pracovní doba firmy, bez které se nic nepodrží; termín udělá jediný člen, vlastník.
    $hours = [['08:00', '16:00']];
    CompanyActions::run($this->company, new SetCalendarSettings([1 => $hours, 2 => $hours, 3 => $hours, 4 => $hours, 5 => $hours], Appointments::SURVEY_MINUTES, null));
    GrantedAreas::install(false);
    reviewTurn($this, CreateAppointmentTool::NAME, HoldTurns::input(Appointments::slot('2026-11-11 09:00'), null, 'Zaměření kotle'));
    reviewUndo($this);

    $held = array_values(array_filter(reviewJobs($this), fn (array $job) => $job['customer_person_id'] === $this->person));
    $cards = reviewCards($this);
    expect($held)->toHaveCount(1)
        ->and($cards)->toHaveCount(1)
        ->and($cards[0]->idempotency_key)->toBe(JobsUnderReview::key($held[0]['id']))
        ->and(reviewVisible($this))->toBe([]);
    HoldTurns::repair();
});

it('případ 7: řemeslník si k zakázce ke kontrole dál zapamatuje, co řekl', function () {
    RoomReturnScene::build($this);
    reviewTurn($this, OpenEnquiryTool::NAME, ['title' => 'Výměna kotle', 'separate_job' => false]);
    reviewUndo($this);
    [$held] = reviewJobs($this);
    $turn = new AssistantTurn((string) Str::uuid7(), $this->company->id, AssistantMode::Tradesman, ConversationTurnSubject::NAME, $this->owner->id, null, (string) Str::uuid7(), 'test-1', CarbonImmutable::now());
    $input = ['subject' => 'job', 'name' => 'Jana', 'kind' => 'fact', 'text' => 'Klíč je u sousedky.', 'affects_customer_or_money' => false, 'about_money' => false];

    $outcome = app(RememberTool::class)->run(new ToolCall('call_remember', RememberTool::NAME, json_encode($input, JSON_THROW_ON_ERROR)), new ToolRun($turn, TurnKey::call($turn->id, 1, 0), Actor::assistantFor($this->company->id, $this->owner->id)));

    expect($outcome->isError)->toBeFalse()
        ->and($outcome->text)->toContain(RememberTool::REMEMBERED)
        ->and(CompanyContext::run($this->company->id, fn () => DB::table('memories')->pluck('job_id')->all()))->toBe([$held['id']]);
});

it('případ 7: paměť zakázky ke kontrole zákazník neslyší, po rozhodnutí řemeslníka ano', function () {
    RoomReturnScene::build($this);
    reviewTurn($this, OpenEnquiryTool::NAME, ['title' => 'Výměna kotle', 'separate_job' => false]);
    reviewUndo($this);
    [$held] = reviewJobs($this);
    [$card] = reviewCards($this);
    expect(Memories::remember($this->company, 'Klíč je u sousedky.', 'job', $held['id'], actor: Actor::tradesman($this->company->id, $this->owner->id))->ok())->toBeTrue();
    $heard = function () {
        Rooms::sms($this->company, '+420731000111', 'Jak to vypadá?');
        $model = FakeModel::swap([Reply::withText('Předám to.'), ReplyTurns::forcedFails()]);
        Turns::run($this->company, $this->jana->roomId);

        return RoomReturnScene::wholePrompt($model->prompts()[0]);
    };

    expect($heard())->not->toContain('Klíč je u sousedky.');
    Proposals::answer($this->company, $this->owner->id, $card->id, ['acknowledged' => true]);
    expect($heard())->toContain('Klíč je u sousedky.');
});

it('případ 8: tah, který vrácení předběhlo až po kontrole zastavení, poptávku nezaloží', function () {
    RoomReturnScene::build($this);
    // Vrácení i jeho zpracování proběhnou mezi kontrolou zastavení tahu a provedením volání.
    $undo = fn () => reviewUndo($this);
    app()->instance(ToolGate::class, new class(app(CountingGate::class), $undo) implements ToolGate
    {
        private bool $fired = false;

        public function __construct(private readonly CountingGate $gate, private readonly Closure $before) {}

        public function decide(ToolCall $call, AssistantTurn $turn): GateVerdict
        {
            if (! $this->fired && $call->name === OpenEnquiryTool::NAME) {
                $this->fired = true;
                ($this->before)();
            }

            return $this->gate->decide($call, $turn);
        }

        public function refuse(ToolCall $call, string $reason): GateVerdict
        {
            return $this->gate->refuse($call, $reason);
        }
    });

    reviewTurn($this, OpenEnquiryTool::NAME, ['title' => 'Výměna kotle', 'separate_job' => false]);
    app(EventConsumers::class)->run();

    expect(RecordingDecision::output('call_mixed')->isError)->toBeTrue()
        ->and(reviewJobs($this))->toBe([])
        ->and(reviewCards($this))->toBe([]);
});

it('případ 9: zakázka, kterou řemeslník před vrácením dal jinému člověku, kartu nedostane', function () {
    RoomReturnScene::build($this);
    reviewTurn($this, OpenEnquiryTool::NAME, ['title' => 'Výměna kotle', 'separate_job' => false]);
    $karel = People::create($this->company, 'Karel', '+420602999888');
    DB::connection(Connections::OWNER)->table('jobs')->where('company_id', $this->company->id)->update(['customer_person_id' => $karel]);
    reviewUndo($this);

    expect(reviewCards($this))->toBe([]);
});

it('případ 8: poptávka z tahu čeká na zámek místnosti, který drží vrácení, a po jeho commitu nevznikne', function () {
    RoomReturnScene::build($this);
    reviewTurn($this, ListJobsTool::NAME, []);
    $turn = array_values(array_filter(Turns::all($this->company), fn (object $turn) => $turn->subject_id === $this->jana->roomId))[0];
    $owner = DB::connection(Connections::OWNER);
    // Zámek, pod kterým vrácení přiřazení zapisuje do Janiny místnosti.
    $key = TransactionLock::key('room', "{$this->company->id}:person:{$this->person}");
    $owner->select('select pg_advisory_lock(hashtextextended(?, 0))', [$key]);
    try {
        $process = AppProcess::start(<<<'PHP'
            Illuminate\Support\Facades\DB::statement("set application_name = 'enquiry_lock_test'");
            $result = app(App\Domain\Actions\Actions::class)->run(
                App\Domain\Actions\Actor::assistant($argv[1]),
                new App\Domain\Jobs\Actions\OpenEnquiry($argv[2], 'Výměna kotle', 'sms', $argv[3], $argv[4]),
                'test-enquiry-lock',
            );
            echo $result->ok() ? 'ok' : $result->rejectionCode('none');
            PHP, [$this->company->id, $this->person, $this->jana->roomId, $turn->id]);
        AppProcess::waitUntilBlocked('enquiry_lock_test', 1, [$process]);
        // Vrácení se zapíše, dokud poptávka čeká na zámek.
        $owner->table('rooms')->where('id', $this->jana->roomId)->update(['assignment_returned_at' => DB::raw('clock_timestamp()'), 'assignment_return_settled_at' => null]);
    } finally {
        $owner->select('select pg_advisory_unlock(hashtextextended(?, 0))', [$key]);
    }
    $process->wait();

    expect($process->isSuccessful())->toBeTrue(AppProcess::output($process))
        ->and(trim($process->getOutput()))->toBe(ReturnedAssignment::REFUSED)
        ->and(reviewJobs($this))->toBe([]);
});

it('případ 10: termín zakázky ke kontrole Báře oporu tvrzení nedá, po rozhodnutí řemeslníka ano', function () {
    $this->travelTo(Appointments::at('2026-11-09 10:00'));
    Turns::startAt(Appointments::at('2026-11-09 10:00'));
    RoomReturnScene::build($this);
    $hours = [['08:00', '16:00']];
    CompanyActions::run($this->company, new SetCalendarSettings([1 => $hours, 2 => $hours, 3 => $hours, 4 => $hours, 5 => $hours], Appointments::SURVEY_MINUTES, null));
    // S povolenou oblastí termínů je podržení rovnou domluvené, takže by oporu dalo.
    GrantedAreas::install(true);
    reviewTurn($this, CreateAppointmentTool::NAME, HoldTurns::input(Appointments::slot('2026-11-11 09:00'), null, 'Zaměření kotle'));
    reviewUndo($this);
    [$appointment] = CompanyContext::run($this->company->id, fn () => Appointment::query()->get()->all());
    [$card] = reviewCards($this);
    $phrase = fn () => CompanyContext::run($this->company->id, fn () => app(AppointmentClaim::class)->phrase(['kind' => AppointmentClaim::NAME, 'appointment_id' => $appointment->id], new ScriptContent([], [], [], [], [], $this->person)));

    expect($phrase())->toBeNull();
    Proposals::answer($this->company, $this->owner->id, $card->id, ['acknowledged' => true]);
    expect($phrase())->not->toBeNull();
    HoldTurns::repair();
});
