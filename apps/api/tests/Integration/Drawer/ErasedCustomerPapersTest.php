<?php

use App\Domain\Actions\Actor;
use App\Domain\Ai\FakeModel;
use App\Domain\Ai\Reply;
use App\Domain\Assistant\Tools\DraftPaper\DraftPaperTool;
use App\Domain\Assistant\Tools\GetRecord\GetRecordTool;
use App\Domain\Assistant\Tools\SearchRecords\SearchRecordsTool;
use App\Domain\Assistant\Tools\SourcedResult;
use App\Domain\Drawer\Records\OfferedRecords;
use App\Domain\Drawer\Records\RecordKinds;
use App\Domain\Drawer\Records\RecordPage;
use App\Domain\Drawer\Records\RecordRow;
use App\Domain\Drawer\Records\TextQuery;
use App\Domain\Jobs\Actions\ChangeJobCustomer;
use App\Domain\Papers\Actions\CreatePaper;
use App\Domain\Papers\Actions\EditPaper;
use App\Domain\Papers\Pdf\RenderPaperPdf;
use App\Domain\People\Actions\ErasePerson;
use App\Support\Tenancy\CompanyContext;
use Illuminate\Support\Facades\Queue;
use Tests\Support\Actions\RunStatement;
use Tests\Support\Appointments;
use Tests\Support\Assistant\BlindFake\BlindFake;
use Tests\Support\Assistant\ReplyTurns;
use Tests\Support\Assistant\TradesmanTurns;
use Tests\Support\CleanDatabase;
use Tests\Support\CompanyActions;
use Tests\Support\Conversations;
use Tests\Support\Jobs;
use Tests\Support\People;

/*
 * Podepsané dokumenty vymazaného zákazníka (#297, zásada „co zůstalo, Bára sama nepoužívá“): nepodepsané výmaz smaže,
 * podepsaný zůstane jako důkaz a řemeslník ho v aplikaci vidí dál. Zámek dokumentu zapíše až podpis (#2289), tady ho
 * nastaví přímý příkaz SQL.
 *
 * | Podepsaný dokument | Bára | Registr za řemeslníka (aplikace) |
 * |---|---|---|
 * | na vymazaném člověku, u jeho zakázky | nevypíše, nenajde názvem ani zakázkou, nepřečte podle adresy; výsledek řekne, že chybí | všechno |
 * | napsaný pro vymazaného, zakázka pak přešla na jiného | totéž | všechno |
 * | napsaný pro něj, po přesunu zakázky přepsaný pro jiného zákazníka | vidí | vidí |
 * | napsaný pro jiného, jeho zakázka pak přešla na vymazaného | nevidí | vidí |
 * | na vymazaném člověku, i když poslední verze jmenuje jiného (stav nastaven přímo v databázi) | nevidí | vidí |
 * | jiného zákazníka | vidí | vidí |
 *
 * | Volání Báry s ID z dřívějška | Výsledek |
 * |---|---|
 * | `draft_paper`: ukázat, upravit, Word | jako neexistující dokument, nic nevznikne |
 * | `get_record`, `search_records` | obsah dokumentu nikde |
 */
uses(CleanDatabase::class);

beforeEach(function () {
    TradesmanTurns::install();
    Queue::fake([RenderPaperPdf::class]);
    $this->scene = Appointments::scene();
    $this->company = $this->scene->company;
    $this->asApp = Actor::tradesman($this->company->id, $this->scene->workerId);
    $this->bara = Actor::assistantFor($this->company->id, $this->scene->workerId);
    $this->novak = People::create($this->company, 'Jan Novák', '+420602555111');
    $this->dvorak = People::create($this->company, 'Petr Dvořák', '+420602555222');
    $this->job = Jobs::create($this->company, $this->novak, 'Koupelna');
    $this->run = function (object $action): array {
        $result = CompanyActions::run($this->company, $action, actor: $this->asApp);
        expect($result->ok())->toBeTrue((string) $result->reason);

        return $result->data;
    };
    $this->paper = fn (string $title, ?string $job, ?string $person = null): string => ($this->run)(new CreatePaper($job, $person, $title, [['type' => 'paragraph', 'slots' => ['text' => 'Záruka pro Nováka je 24 měsíců.']]]))['paper_id'];
    $this->lock = fn (string $id) => CompanyActions::run($this->company, new RunStatement('update papers set locked_at = now() where id = ?', [$id]));
    $this->moveJob = fn (string $job) => ($this->run)(new ChangeJobCustomer($job, $this->dvorak, Jobs::load($this->company, $job)->version));
    $this->erase = fn () => ($this->run)(new ErasePerson($this->novak));
    $this->in = fn (Closure $read) => CompanyContext::run($this->company->id, fn () => $read(app(RecordKinds::class)));
    $this->list = fn (Actor $as, array $filters = []): RecordPage => ($this->in)(fn (RecordKinds $kinds) => $kinds->list($kinds->query('papers', $filters), $as));
    $this->search = fn (Actor $as, string $text): RecordPage => ($this->in)(fn (RecordKinds $kinds) => $kinds->search(new TextQuery($text), $kinds->query('papers'), $as));
    $this->ids = fn (RecordPage $page): array => array_map(fn (RecordRow $row) => $row->address->id, $page->items);
});

it('podepsaný dokument vymazaného Bára nevypíše, nenajde ani nepřečte; aplikace ho ukazuje dál', function (bool $onJob) {
    $paper = $onJob ? ($this->paper)('Záruční list', $this->job) : ($this->paper)('Záruční list', null, $this->novak);
    $other = ($this->paper)('Záruční list', null, $this->dvorak);
    ($this->lock)($paper);
    ($this->lock)($other);
    $read = fn (Actor $as, string $id): array => ($this->in)(fn (RecordKinds $kinds) => [$kinds->readForModel("papers/{$id}", $as)['title'] ?? null, $kinds->row("papers/{$id}", $as)?->title]);
    // Před výmazem s ním Bára pracuje.
    expect($read($this->bara, $paper))->toBe(['Záruční list', 'Záruční list'])
        ->and(($this->ids)(($this->list)($this->bara)))->toBe([$other, $paper]);

    ($this->erase)();

    $filter = $onJob ? ['job_id' => $this->job] : ['person_id' => $this->novak];
    expect(($this->ids)(($this->list)($this->bara)))->toBe([$other])
        ->and(($this->ids)(($this->list)($this->bara, $filter)))->toBe([])
        ->and(($this->ids)(($this->search)($this->bara, 'Záruční')))->toBe([$other])
        ->and($read($this->bara, $paper))->toBe([null, null])
        ->and($read($this->bara, $other))->toBe(['Záruční list', 'Záruční list'])
        ->and(($this->ids)(($this->list)($this->asApp)))->toBe([$other, $paper])
        ->and(($this->ids)(($this->list)($this->asApp, $filter)))->toBe([$paper])
        ->and(($this->ids)(($this->search)($this->asApp, 'Záruční')))->toBe([$other, $paper])
        ->and($read($this->asApp, $paper))->toBe(['Záruční list', 'Záruční list']);
})->with(['u zakázky' => [true], 'na člověku' => [false]]);

it('výpis a hledání Báře řeknou, že dokumenty vymazaného chybí a kde je řemeslník má', function () {
    ($this->lock)(($this->paper)('Záruční list', $this->job));
    ($this->erase)();
    $listed = ($this->list)($this->bara, ['job_id' => $this->job]);
    $found = ($this->search)($this->bara, 'Koupelna');

    expect([$listed->items, $listed->hidden])->toBe([[], 1])
        ->and(SourcedResult::page('list_records', $listed, 'NIC TAKOVÉHO')->text)->toContain(sprintf(OfferedRecords::HIDDEN, 1))->not->toContain('NIC TAKOVÉHO')
        ->and([$found->items, $found->hidden])->toBe([[], 1])
        ->and(SourcedResult::matches('search_records', $found, 'NIC TAKOVÉHO')->text)->toContain('NIC TAKOVÉHO '.OfferedRecords::SEARCHED)
        ->and(($this->list)($this->asApp, ['job_id' => $this->job])->hidden)->toBe(0);
});

it('u zakázky, která přešla na jiného zákazníka, rozhoduje, pro koho je psaná poslední verze', function () {
    $second = Jobs::create($this->company, $this->novak, 'Terasa');
    $theirs = ($this->paper)('Smlouva s Novákem', $this->job);
    $rewritten = ($this->paper)('Smlouva', $second);
    ($this->moveJob)($this->job);
    ($this->moveJob)($second);
    ($this->run)(new EditPaper($rewritten, 1, 'Smlouva s Dvořákem'));
    ($this->lock)($theirs);
    ($this->lock)($rewritten);

    ($this->erase)();

    expect(($this->ids)(($this->list)($this->bara)))->toBe([$rewritten])
        ->and(($this->ids)(($this->list)($this->asApp)))->toBe([$rewritten, $theirs]);
});

it('dokument vymazaného je i ten, který mu patří jen zakázkou nebo jen vazbou na člověka', function () {
    $job = Jobs::create($this->company, $this->dvorak, 'Plot');
    $byJob = ($this->paper)('Smlouva o plotu', $job);
    $byPerson = ($this->paper)('Potvrzení', null, $this->dvorak);
    $other = ($this->paper)('Záruční list', null, $this->dvorak);
    ($this->run)(new ChangeJobCustomer($job, $this->novak, Jobs::load($this->company, $job)->version));
    // Obě verze jmenují Dvořáka; vazbu na člověka přepíše přímý příkaz SQL.
    CompanyActions::run($this->company, new RunStatement('update papers set person_id = ? where id = ?', [$this->novak, $byPerson]));
    array_map($this->lock, [$byJob, $byPerson, $other]);

    ($this->erase)();

    expect(($this->ids)(($this->list)($this->bara)))->toBe([$other])
        ->and(($this->ids)(($this->list)($this->asApp)))->toBe([$other, $byPerson, $byJob]);
});

it('ID dokumentu z dřívějška Báře obsah nevydá: draft_paper ho nezná, čtení a hledání ho nenesou', function () {
    $paper = ($this->paper)('Záruční list', $this->job);
    ($this->lock)($paper);
    ($this->erase)();
    Queue::fake([RenderPaperPdf::class]);
    BlindFake::knows($paper, 'ID dokumentu z doby před výmazem');
    $none = ['paper_id' => $paper, 'job_id' => null, 'name' => null, 'person_id' => null, 'title' => null, 'blocks' => null, 'signers' => null, 'format' => null];
    $calls = [
        [DraftPaperTool::NAME, $none],
        [DraftPaperTool::NAME, [...$none, 'title' => 'Záruka']],
        [DraftPaperTool::NAME, [...$none, 'format' => 'docx']],
        [GetRecordTool::NAME, ['address' => "papers/{$paper}"]],
        [SearchRecordsTool::NAME, ['query' => 'Záruční']],
    ];
    $model = FakeModel::swap([...array_map(fn (array $call, int $i) => Reply::withToolCall($call[0], $call[1], id: "call_erased_paper_{$i}"), $calls, array_keys($calls)), Reply::withText('Hotovo.')]);
    Conversations::append($this->scene->tradesman(), $this->scene->workerId, 'text_user', ['text' => 'Udělej záruční list jako ten poslední.']);
    TradesmanTurns::run($this->scene);

    $results = ReplyTurns::results($model);
    expect(array_slice($results, 0, 3))->toBe(array_fill(0, 3, [DraftPaperTool::NO_PAPER, true]))
        ->and($results[3][0])->toContain(GetRecordTool::MISSING)
        ->and($results[4][0])->toContain(OfferedRecords::SEARCHED)
        ->and(implode("\n", array_column($results, 0)))->not->toContain('24 měsíců')
        ->and(Queue::pushed(RenderPaperPdf::class)->all())->toBe([]);
});
