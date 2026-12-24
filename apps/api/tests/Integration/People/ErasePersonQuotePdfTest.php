<?php

use App\Domain\Actions\Actor;
use App\Domain\Documents\Pdf\Fake\FakeRenderer;
use App\Domain\Documents\Pdf\PdfRenderer;
use App\Domain\Documents\Pdf\PdfSource;
use App\Domain\Files\Files;
use App\Domain\Files\Internal\Jobs\ScanFileObject;
use App\Domain\Files\Internal\Storage\ObjectStore;
use App\Domain\Jobs\Actions\ChangeJobCustomer;
use App\Domain\People\Actions\ErasePerson;
use App\Domain\People\Merge\UnmergedPerson;
use App\Domain\Quotes\Actions\CreateQuote;
use App\Domain\Quotes\Actions\EditQuote;
use App\Domain\Quotes\Actions\RecordQuoteRender;
use App\Domain\Quotes\Actions\SendQuote;
use App\Domain\Quotes\Files\Retention\QuotePdfRetention;
use App\Domain\Quotes\Pdf\RenderQuotePdf;
use App\Domain\Quotes\Quote;
use App\Support\Tenancy\CompanyContext;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;
use Tests\Support\CleanDatabase;
use Tests\Support\Companies;
use Tests\Support\CompanyActions;
use Tests\Support\Documents\DocumentDrafts;
use Tests\Support\Files\FileFixtures;
use Tests\Support\Files\HookedObjectStore;
use Tests\Support\Files\MemoryObjectStore;
use Tests\Support\Jobs;
use Tests\Support\People;
use Tests\Support\Quotes;

/*
 * PDF odeslaných nabídek po výmazu zákazníka (#1569) přes `ErasePerson` (šev 1). Rozhodnutí zakladatele 23. 12. 2026:
 * „Smazat, přijatou nabídku nechat“.
 *
 * | PDF | Po výmazu |
 * |---|---|
 * | odeslané nabídky, na kterou neodpověděl | smazané i z úložiště |
 * | verze, kterou přijal | zůstane |
 * | starší odeslané verze přijaté nabídky | smazané i z úložiště |
 * | poslední odeslané verze nabídky u zakázky s vystaveným dokladem, i když ji nepřijal | zůstane, starší verze smazané |
 * | nabídky jiného zákazníka, i odeslané až novému zákazníkovi přepsané zakázky | zůstane |
 * | odeslané verze, jejíž render se spustil až po výmazu | nevznikne; přijaté verze vznikne |
 * | render, během kterého výmaz proběhl (před uložením i po něm) | nezůstane záznam, soubor ani obsah |
 */

uses(CleanDatabase::class);

beforeEach(function () {
    FileFixtures::bindRetention();
    $this->travelTo('2026-12-12 15:30:00');
    Queue::fake([ScanFileObject::class, RenderQuotePdf::class]);
    app()->instance(ObjectStore::class, new MemoryObjectStore);
    $this->company = Companies::create('Hájek podlahy');
    $this->quote = Quotes::create($this->company);
    $this->job = Quotes::load($this->company, $this->quote)->job_id;
    $this->send = function (string $quote, int $version = 1): string {
        expect(Quotes::run($this->company, SendQuote::direct($quote, $version))->ok())->toBeTrue();

        return Quotes::revision($this->company, $quote)->id;
    };
    $this->render = fn (string $revision) => app()->call([new RenderQuotePdf($this->company->id, $revision), 'handle']);
    $this->erase = function (): void {
        $result = CompanyActions::run($this->company, new ErasePerson(Jobs::load($this->company, $this->job)->customer_person_id));
        expect($result->ok())->toBeTrue($result->reason ?? '');
    };
    $this->rendered = fn (): array => CompanyContext::run($this->company->id, fn () => DB::table('quote_renders')->orderBy('id')->pluck('revision_id')->all());
    $this->contents = fn (): array => CompanyContext::run($this->company->id, fn () => DB::table('file_objects')->pluck('storage_key', 'sha256')->all());
});

/** @param  array<string, string>  $keys */
function storedQuotePdfs(array $keys): int
{
    return count(array_filter($keys, FileFixtures::stored(...)));
}

it('PDF odeslané nabídky zmizí i z úložiště, PDF jiného zákazníka zůstane', function () {
    ($this->render)(($this->send)($this->quote));
    $erased = ($this->contents)();
    $this->travel(1)->minutes();
    $neighbour = ($this->send)(Quotes::create($this->company, '777222333'));
    ($this->render)($neighbour);
    expect(storedQuotePdfs(($this->contents)()))->toBe(2);

    ($this->erase)();

    expect(($this->rendered)())->toBe([$neighbour])
        ->and(storedQuotePdfs($erased))->toBe(0)
        ->and(storedQuotePdfs(($this->contents)()))->toBe(1)
        ->and(CompanyActions::count($this->company, 'files'))->toBe(1);
});

it('PDF nabídky odeslané až novému zákazníkovi přepsané zakázky výmaz původního nesmaže', function () {
    $original = Jobs::load($this->company, $this->job)->customer_person_id;
    $petr = People::create($this->company, 'Petr Malý', '+420777000333');
    expect(Quotes::run($this->company, new ChangeJobCustomer($this->job, $petr, Jobs::load($this->company, $this->job)->version))->ok())->toBeTrue();
    $sent = ($this->send)($this->quote);
    ($this->render)($sent);

    expect(CompanyActions::run($this->company, new ErasePerson($original))->ok())->toBeTrue()
        ->and(($this->rendered)())->toBe([$sent])
        ->and(storedQuotePdfs(($this->contents)()))->toBe(1);
});

it('PDF přijaté verze zůstane, starší odeslaná verze téže nabídky zmizí', function () {
    $first = ($this->send)($this->quote);
    ($this->render)($first);
    $old = ($this->contents)();
    expect(CompanyActions::run($this->company, new EditQuote($this->quote, 2, Quotes::content('Pokládka dlažby')))->ok())->toBeTrue();
    $accepted = ($this->send)($this->quote, 3);
    ($this->render)($accepted);
    Quotes::setState($this->company, $this->quote, Quote::ACCEPTED);

    ($this->erase)();

    expect(($this->rendered)())->toBe([$accepted])
        ->and(storedQuotePdfs($old))->toBe(0)
        ->and(storedQuotePdfs(($this->contents)()))->toBe(1);
});

it('u zakázky s vystaveným dokladem zůstane PDF poslední odeslané verze, i když ji zákazník nepřijal, a vznikne i po výmazu', function (bool $before) {
    $first = ($this->send)($this->quote);
    ($this->render)($first);
    $old = ($this->contents)();
    expect(CompanyActions::run($this->company, new EditQuote($this->quote, 2, Quotes::content('Pokládka dlažby')))->ok())->toBeTrue();
    $invoiced = ($this->send)($this->quote, 3);
    DocumentDrafts::issue($this->company, DocumentDrafts::create($this->company, job: $this->job));
    if ($before) {
        ($this->render)($invoiced);
    }

    ($this->erase)();
    ($this->render)($first);
    ($this->render)($invoiced);

    expect(($this->rendered)())->toBe([$invoiced])
        ->and(storedQuotePdfs($old))->toBe(0)
        ->and(storedQuotePdfs(($this->contents)()))->toBe(1);
})->with(['uložené před výmazem' => true, 'uložené až po výmazu' => false]);

it('render spuštěný až po výmazu PDF neuloží, u přijaté verze ano', function () {
    $sent = ($this->send)($this->quote);
    $second = CompanyActions::string(CompanyActions::run($this->company, new CreateQuote($this->job, Quotes::content('Vícepráce')))->data['quote_id'] ?? null, 'Nabídka nevznikla.');
    $accepted = ($this->send)($second);
    Quotes::setState($this->company, $second, Quote::ACCEPTED);
    ($this->erase)();

    ($this->render)($sent);
    ($this->render)($accepted);

    expect(($this->rendered)())->toBe([$accepted])
        ->and(app(FakeRenderer::class)->rendered)->toHaveCount(1)
        ->and(CompanyActions::count($this->company, 'files'))->toBe(1);
    $file = app(Files::class)->storeTrusted(Actor::system($this->company->id), FileFixtures::stream('%PDF-pozdě'), 'job', $this->job, QuotePdfRetention::NAME);
    $late = CompanyActions::run($this->company, new RecordQuoteRender($sent, $file, hash('sha256', '%PDF-pozdě'), str_repeat('a', 64), 'fake'));
    expect($late->rejectionCode(''))->toBe(UnmergedPerson::ERASED);
});

it('výmaz během renderu: nezůstane záznam, soubor ani obsah', function (bool $whileStoring) {
    $revision = ($this->send)($this->quote);
    if ($whileStoring) {
        app()->instance(ObjectStore::class, new HookedObjectStore($this->erase));
    } else {
        app()->instance(PdfRenderer::class, new class($this->erase) implements PdfRenderer
        {
            public function __construct(private readonly Closure $whileRendering) {}

            public function name(): string
            {
                return 'erasing';
            }

            public function version(): string
            {
                return 'fake';
            }

            public function render(PdfSource $source): string
            {
                ($this->whileRendering)();

                return app(FakeRenderer::class)->render($source);
            }
        });
    }

    ($this->render)($revision);

    expect(($this->rendered)())->toBe([])
        ->and(CompanyActions::count($this->company, 'files'))->toBe(0)
        ->and(($this->contents)())->toBe([]);
})->with(['před uložením' => false, 'při ukládání' => true]);
