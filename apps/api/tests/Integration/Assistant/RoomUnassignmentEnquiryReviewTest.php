<?php

use App\Domain\Ai\FakeModel;
use App\Domain\Ai\Reply;
use App\Domain\Assistant\Tools\JobStatus\JobStatusTool;
use App\Domain\Assistant\Tools\JobsUnderReview;
use App\Domain\Assistant\Tools\OpenEnquiry\OpenEnquiryTool;
use App\Domain\Assistant\Tools\OpenJobs\OpenJobsTool;
use App\Domain\Assistant\Tools\SaveJobAddress\SaveJobAddressTool;
use App\Domain\Assistant\Tools\ToolOutcome;
use App\Domain\Events\EventConsumers;
use App\Domain\Proposals\Proposal;
use App\Domain\Proposals\ProposalStatus;
use App\Domain\Proposals\Subjects\Room\RoomSubject;
use App\Support\Tenancy\CompanyContext;
use App\Support\Tenancy\Connections;
use Illuminate\Support\Facades\DB;
use Tests\Support\Assistant\AddressTurns;
use Tests\Support\Assistant\RecordingDecision;
use Tests\Support\Assistant\RoomReturnScene;
use Tests\Support\Assistant\Turns;
use Tests\Support\CleanDatabase;
use Tests\Support\Proposals;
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
 *  6. Totéž platí pro poptávku, kterou založilo uložení adresy.
 * Petr je člověk z původní místnosti, Jana ta, ke které se jeho zpráva omylem přiřadila.
 */
uses(CleanDatabase::class);

afterEach(fn () => Turns::repairInserts());

/** Tah nad Janinou místností, ve kterém model zavolá `$tool` se vstupem `$input`. */
function reviewTurn(mixed $test, string $tool, array $input): void
{
    FakeModel::swap([Reply::withToolCall($tool, $input, id: 'call_mixed'), Reply::withText('Vyřídím.')]);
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
    FakeModel::swap([Reply::withToolCall($tool, $input, id: 'call_read'), Reply::withText('Předám to.')]);
    Turns::run($test->company, $test->jana->roomId);

    return RecordingDecision::output('call_read');
}

/** @return list<string> ID zakázek, které Bára u Jany vidí v `list_open_jobs` */
function reviewVisible(mixed $test): array
{
    $outcome = reviewRead($test, OpenJobsTool::NAME);

    return array_column(json_decode($outcome->text, true, flags: JSON_THROW_ON_ERROR)['body'], 'id');
}

it('případ 1 a 2: poptávka ze smíšeného tahu zůstane Janě, řemeslník dostane kartu a Bára ji do rozhodnutí nevidí', function () {
    RoomReturnScene::build($this);
    reviewTurn($this, OpenEnquiryTool::NAME, ['title' => 'Výměna kotle']);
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
    $status = reviewRead($this, JobStatusTool::NAME, ['job_id' => $jobs[0]['id']]);
    expect($status->isError)->toBeTrue()
        ->and($status->text)->toBe(JobStatusTool::NOT_FOUND);
});

it('případ 2: uložení adresy bez job_id poptávku ke kontrole nevezme', function () {
    RoomReturnScene::build($this);
    reviewTurn($this, OpenEnquiryTool::NAME, ['title' => 'Výměna kotle']);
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
    reviewTurn($this, OpenEnquiryTool::NAME, ['title' => 'Výměna kotle']);
    reviewUndo($this);
    [$card] = reviewCards($this);

    expect(Proposals::answer($this->company, $this->owner->id, $card->id, ['acknowledged' => true])->ok())->toBeTrue()
        ->and(reviewVisible($this))->toBe([reviewJobs($this)[0]['id']]);
});

it('případ 4: poptávka z tahu jen nad Janinou zprávou ke kontrole nejde', function () {
    RoomReturnScene::meet($this);
    reviewTurn($this, OpenEnquiryTool::NAME, ['title' => 'Oprava kohoutku']);
    RoomReturnScene::assign($this);
    RoomReturnScene::petrWrites($this);
    reviewUndo($this);

    expect(reviewJobs($this))->toHaveCount(1)
        ->and(reviewCards($this))->toBe([])
        ->and(reviewVisible($this))->toBe([reviewJobs($this)[0]['id']]);
});

it('případ 5: opakované zpracování vrácení kartu nezdvojí, ani když ji řemeslník už rozhodl', function () {
    RoomReturnScene::build($this);
    reviewTurn($this, OpenEnquiryTool::NAME, ['title' => 'Výměna kotle']);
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
