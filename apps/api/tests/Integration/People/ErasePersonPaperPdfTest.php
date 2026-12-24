<?php

use App\Domain\Actions\Actor;
use App\Domain\Files\Files;
use App\Domain\Files\Internal\Jobs\ScanFileObject;
use App\Domain\Files\Internal\Storage\ObjectStore;
use App\Domain\Jobs\Actions\ChangeJobCustomer;
use App\Domain\Papers\Actions\CreatePaper;
use App\Domain\Papers\Actions\DiscardPaper;
use App\Domain\Papers\Actions\EditPaper;
use App\Domain\Papers\Actions\RecordPaperRender;
use App\Domain\Papers\Files\Retention\PaperPdfRetention;
use App\Domain\Papers\Files\Subject\PaperSubject;
use App\Domain\Papers\Pdf\RenderPaperPdf;
use App\Domain\People\Actions\ErasePerson;
use App\Support\Tenancy\CompanyContext;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;
use Tests\Support\Actions\RunStatement;
use Tests\Support\CleanDatabase;
use Tests\Support\Companies;
use Tests\Support\CompanyActions;
use Tests\Support\Files\FileFixtures;
use Tests\Support\Files\HookedObjectStore;
use Tests\Support\Files\MemoryObjectStore;
use Tests\Support\Jobs;
use Tests\Support\People;

/*
 * PDF dokumentů po výmazu člověka (#1569) přes `ErasePerson` (šev 1). Které dokumenty a verze výmaz smaže, zkouší
 * `PaperPersonsTest` (#2297).
 *
 * | PDF | Po výmazu |
 * |---|---|
 * | nezamčeného dokumentu na člověku, na sloučeném do něj nebo u jeho zakázky, i zahozeného | smazané i z úložiště |
 * | uložené k jeho dokumentu, vykreslení ještě nemá | smazané i z úložiště |
 * | podepsaného dokumentu, i právě ukládané | zůstane |
 * | dokumentu jiného zákazníka, i právě ukládané | zůstane a jde zapsat |
 * | dokumentu zakázky, která změnila zákazníka: verze pro vymazaného, i vykreslená až po změně | smazané i z úložiště |
 * | téhož dokumentu: verze pro jiného zákazníka před ním i po něm, i právě ukládané | zůstane |
 * | dokument té zakázky, který výmaz smazal celý | smazané i z úložiště |
 * | výmaz proběhl během ukládání PDF | nezůstane záznam, soubor ani obsah |
 * | výmaz ho během ukládání nenašel (zakázka už patří jinému) | smaže ho sám job |
 * | Word (#2287, skutečný pandoc) | stejně jako PDF |
 */

uses(CleanDatabase::class);

beforeEach(function () {
    FileFixtures::bindRetention();
    $this->travelTo('2026-12-12 15:30:00');
    Queue::fake([ScanFileObject::class, RenderPaperPdf::class]);
    app()->instance(ObjectStore::class, new MemoryObjectStore);
    $this->company = Companies::create('Hájek');
    $this->erased = People::create($this->company, 'Jana Horáková', '+420777000111');
    $this->neighbour = People::create($this->company, 'Petr Soused', '+420777000222');
    $this->tradesman = Actor::tradesman($this->company->id, '0190a000-0000-7000-8000-000000000001');
    $this->system = Actor::system($this->company->id);
    $this->blocks = fn (string $text): array => [['type' => 'paragraph', 'slots' => ['text' => $text]]];
    $this->create = fn (?string $jobId, ?string $personId, string $title): string => CompanyActions::string(
        CompanyActions::run($this->company, new CreatePaper($jobId, $personId, $title, ($this->blocks)($title)), actor: $this->tradesman)->data['paper_id'] ?? null, 'Dokument nevznikl.',
    );
    $this->edit = fn (string $id, int $version, string $title) => expect(CompanyActions::run($this->company, new EditPaper($id, $version, $title, ($this->blocks)($title)), actor: $this->tradesman)->ok())->toBeTrue();
    $this->lock = fn (string $id) => CompanyActions::run($this->company, new RunStatement('update papers set locked_at = now() where id = ?', [$id]));
    $this->move = fn (string $job, string $customer) => expect(CompanyActions::run($this->company, new ChangeJobCustomer($job, $customer, Jobs::load($this->company, $job)->version), actor: $this->tradesman)->ok())->toBeTrue();
    // Klíče obsahů podle ID souboru.
    $this->pdfs = fn (): array => CompanyContext::run($this->company->id, fn () => DB::table('files')
        ->join('file_objects', 'file_objects.id', '=', 'files.object_id')->orderBy('files.id')->pluck('file_objects.storage_key', 'files.id')->all());
    // Vykreslí verzi a vrátí ID souboru.
    $this->render = function (string $id, int $number = 1, string $format = 'pdf'): string {
        $before = ($this->pdfs)();
        app()->call([new RenderPaperPdf($this->company->id, $id, $number, $format), 'handle']);
        $new = array_keys(array_diff_key(($this->pdfs)(), $before));
        expect($new)->toHaveCount(1);

        return $new[0];
    };
    // PDF, které se právě uložilo a řádek vykreslení ještě nemá.
    $this->storing = fn (string $id, string $content): string => app(Files::class)
        ->storeTrusted($this->system, FileFixtures::stream("%PDF-{$content}"), PaperSubject::NAME, $id, PaperPdfRetention::NAME);
    $this->record = fn (string $id, int $number, string $file, string $content) => CompanyActions::run(
        $this->company, new RecordPaperRender($id, $number, $file, hash('sha256', "%PDF-{$content}"), str_repeat('a', 64), 'fake'), actor: $this->system,
    );
    $this->erase = function (): void {
        $result = CompanyActions::run($this->company, new ErasePerson($this->erased));
        expect($result->ok())->toBeTrue($result->reason ?? '');
    };
    /** Výmaz nechá právě soubory `$kept` i s obsahem; obsah ostatních zmizí z úložiště. */
    $this->expectKept = function (array $kept): void {
        $before = ($this->pdfs)();
        ($this->erase)();
        expect(array_keys(($this->pdfs)()))->toEqualCanonicalizing($kept)
            ->and(array_keys(array_filter($before, FileFixtures::stored(...))))->toEqualCanonicalizing($kept);
    };
});

it('PDF smazaných dokumentů vymazaného zmizí i z úložiště, PDF jiného zákazníka zůstane, i právě ukládané', function () {
    $merged = People::create($this->company, 'Jana H.', '+420777000333');
    ($this->render)(($this->create)(Jobs::create($this->company, $this->erased), null, 'U zakázky'));
    ($this->render)(($this->create)(null, $this->erased, 'Na člověku'));
    ($this->render)(($this->create)(null, $merged, 'Na sloučeném'));
    ($this->render)($discarded = ($this->create)(null, $this->erased, 'Zahozený'));
    expect(CompanyActions::run($this->company, new DiscardPaper($discarded, 1), actor: $this->tradesman)->ok())->toBeTrue();
    ($this->storing)(($this->create)(null, $this->erased, 'Ukládaný'), 'jeho');
    People::merge($this->company, $merged, $this->erased);
    $rendered = ($this->render)(($this->create)(Jobs::create($this->company, $this->neighbour), null, 'Souseda'));
    $storing = ($this->storing)($theirs = ($this->create)(null, $this->neighbour, 'Souseda, ukládaný'), 'souseda');
    expect(($this->pdfs)())->toHaveCount(7);

    ($this->expectKept)([$rendered, $storing]);

    expect(($this->record)($theirs, 1, $storing, 'souseda')->ok())->toBeTrue();
});

it('PDF podepsaného dokumentu zůstane, i to, které se právě ukládá', function () {
    $job = Jobs::create($this->company, $this->erased);
    $moved = Jobs::create($this->company, $this->erased);
    $kept = [
        ($this->render)($onJob = ($this->create)($job, null, 'U zakázky')),
        ($this->render)($onPerson = ($this->create)(null, $this->erased, 'Na člověku')),
        ($this->storing)($current = ($this->create)($job, null, 'Ukládaný'), 'ukládaný'),
        ($this->storing)($former = ($this->create)($moved, null, 'Ukládaný u přepsané'), 'přepsaná'),
    ];
    array_map($this->lock, [$onJob, $onPerson, $current, $former]);
    ($this->move)($moved, $this->neighbour);

    ($this->expectKept)($kept);

    expect(($this->record)($current, 1, $kept[2], 'ukládaný')->ok())->toBeTrue()
        ->and(($this->record)($former, 1, $kept[3], 'přepsaná')->ok())->toBeTrue();
});

it('u zakázky, která změnila zákazníka, zmizí jen PDF z doby vymazaného', function () {
    $job = Jobs::create($this->company, $this->neighbour);
    $id = ($this->create)($job, null, 'Pro souseda poprvé');
    $before = [($this->render)($id), ($this->storing)($id, 'před ním')];
    ($this->move)($job, $this->erased);
    ($this->edit)($id, 1, 'Pro Horákovou');
    ($this->render)($id, 2);
    ($this->storing)($id, 'jeho');
    ($this->move)($job, $this->neighbour);
    ($this->edit)($id, 2, 'Pro souseda podruhé');
    $after = ($this->render)($id, 3);
    ($this->edit)($id, 3, 'Pro souseda potřetí');
    $storing = ($this->storing)($id, 'po něm');

    ($this->expectKept)([...$before, $after, $storing]);

    expect(($this->record)($id, 4, $storing, 'po něm')->ok())->toBeTrue();
});

it('PDF verze pro vymazaného zmizí, i když se vykreslilo až po přesunu zakázky, a PDF nového zákazníka zůstane', function () {
    $job = Jobs::create($this->company, $this->erased);
    $id = ($this->create)($job, null, 'Pro Horákovou');
    ($this->move)($job, $this->neighbour);
    ($this->render)($id);
    ($this->edit)($id, 1, 'Pro souseda');
    $theirs = ($this->render)($id, 2);
    ($this->edit)($id, 2, 'Pro souseda podruhé');
    $storing = ($this->storing)($id, 'souseda');

    ($this->expectKept)([$theirs, $storing]);
});

it('dokument přepsané zakázky, který výmaz smazal celý, nenechá ani PDF vykreslené až po přepsání', function () {
    $job = Jobs::create($this->company, $this->erased);
    $id = ($this->create)($job, null, 'Pro Horákovou');
    ($this->move)($job, $this->neighbour);
    ($this->render)($id);

    ($this->expectKept)([]);
});

it('výmaz během ukládání souboru: nezůstane záznam, soubor ani obsah', function (string $format) {
    $id = ($this->create)(null, $this->erased, 'Pro Horákovou');
    app()->instance(ObjectStore::class, new HookedObjectStore($this->erase));

    app()->call([new RenderPaperPdf($this->company->id, $id, 1, $format), 'handle']);

    expect(CompanyActions::count($this->company, 'paper_renders'))->toBe(0)
        ->and(CompanyActions::count($this->company, 'files'))->toBe(0)
        ->and(CompanyActions::count($this->company, 'file_objects'))->toBe(0);
})->with(['pdf', 'docx']);

it('soubor verze pro vymazaného, který výmaz během ukládání nenašel, po sobě uklidí sám job', function (string $format) {
    $job = Jobs::create($this->company, $this->erased);
    $id = ($this->create)($job, null, 'Pro Horákovou');
    ($this->move)($job, $this->neighbour);
    // Soubor vzniká až po přepsání zakázky a řádek ještě nemá, takže ho výmaz bere jako sousedův ({@see PaperSubject::whereErased()}).
    app()->instance(ObjectStore::class, new HookedObjectStore(function () use ($id) {
        ($this->edit)($id, 1, 'Pro souseda');
        ($this->erase)();
        expect(CompanyActions::count($this->company, 'files'))->toBe(1);
    }));

    app()->call([new RenderPaperPdf($this->company->id, $id, 1, $format), 'handle']);

    expect(CompanyActions::count($this->company, 'paper_renders'))->toBe(0)
        ->and(CompanyActions::count($this->company, 'files'))->toBe(0)
        ->and(CompanyActions::count($this->company, 'file_objects'))->toBe(0);
})->with(['pdf', 'docx']);

it('Word zmizí i z úložiště tam, kde PDF, a zůstane u podepsaného dokumentu a u jiného zákazníka', function () {
    $erased = ($this->create)(null, $this->erased, 'Na člověku');
    ($this->render)($erased);
    ($this->render)($erased, format: 'docx');
    $locked = ($this->create)(null, $this->erased, 'Podepsaný');
    $theirs = ($this->create)(null, $this->neighbour, 'Souseda');
    $kept = [($this->render)($locked, format: 'docx'), ($this->render)($theirs, format: 'docx')];
    ($this->lock)($locked);

    ($this->expectKept)($kept);
});

it('Word verze pro vymazaného zmizí i u zakázky, která už patří jinému, a Word nového zákazníka zůstane', function () {
    $job = Jobs::create($this->company, $this->erased);
    $id = ($this->create)($job, null, 'Pro Horákovou');
    ($this->move)($job, $this->neighbour);
    ($this->render)($id, format: 'docx');
    ($this->edit)($id, 1, 'Pro souseda');
    $theirs = ($this->render)($id, 2, 'docx');

    ($this->expectKept)([$theirs]);
});
