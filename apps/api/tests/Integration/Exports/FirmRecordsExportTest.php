<?php

use App\Domain\Actions\Actor;
use App\Domain\Ai\Reply;
use App\Domain\Assistant\PersonErasure\EraseTurnLog;
use App\Domain\Assistant\Tools\GetRecord\GetRecordTool;
use App\Domain\Company\Actions\SetHomeBase;
use App\Domain\Company\HomeBase\HomeBase;
use App\Domain\Exports\Archive\ArchiveStore;
use App\Domain\Exports\Parts\CompanyProfile\CompanyProfilePart;
use App\Domain\Exports\Parts\Conversation\ConversationPart;
use App\Domain\Exports\Parts\HandoverProtocols\HandoverProtocolsPart;
use App\Domain\Exports\Parts\Papers\PapersPart;
use App\Domain\Exports\Parts\RecordsFile;
use App\Domain\Files\Files;
use App\Domain\Files\Internal\Jobs\DeleteErasedContent;
use App\Domain\Files\Internal\Jobs\ScanFileObject;
use App\Domain\Files\Internal\Storage\ObjectStore;
use App\Domain\HandoverProtocols\Actions\DraftHandoverProtocol;
use App\Domain\HandoverProtocols\Actions\SignHandoverProtocol;
use App\Domain\HandoverProtocols\Content\HandoverContent;
use App\Domain\HandoverProtocols\Pdf\RenderHandoverPdf;
use App\Domain\HandoverProtocols\Signing\HandoverSignatureRetention;
use App\Domain\Papers\Actions\CreatePaper;
use App\Domain\Papers\Actions\DiscardPaper;
use App\Domain\Papers\Actions\EditPaper;
use App\Domain\Papers\Pdf\RenderPaperPdf;
use App\Domain\People\Actions\ErasePerson;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Str;
use Tests\Support\Actions\RunStatement;
use Tests\Support\Appointments;
use Tests\Support\Assistant\BlindFake\BlindFake;
use Tests\Support\Assistant\TradesmanTurns;
use Tests\Support\Assistant\Turns;
use Tests\Support\CleanDatabase;
use Tests\Support\Companies;
use Tests\Support\CompanyActions;
use Tests\Support\Conversations;
use Tests\Support\Files\FileFixtures;
use Tests\Support\Files\MemoryObjectStore;

/*
 * Údaje firmy, rozhovor s Bárou, předávací protokoly a dokumenty v exportu „Odnes si všechno“ (#1622): tvar podle
 * `docs/architektura/export-dat.md`. Render PDF je fake (phpunit.xml), Word vzniká skutečným pandocem.
 *
 * | Situace | Výsledek |
 * |---|---|
 * | firma s pracovní dobou a členem | jeden záznam s nimi |
 * | rozhovor | texty a bloky v pořadí, i přes hranici stránky; místo karty ani přemýšlení ne |
 * | druhý aktivní člen | rozhovor v exportu není |
 * | vymazaný člověk | jeho tahy, rozepsaný protokol a nepodepsaný dokument nikde; podepsané zůstávají |
 * | podepsaný protokol | záznam a PDF; bez PDF je ve výčtu, rozepsaný ne |
 * | dokument | všechny verze, PDF a vyžádaný Word; ve výčtu jen poslední verze bez PDF; zahozený nikde |
 * | cizí firma | nic |
 */

uses(CleanDatabase::class);

beforeEach(function () {
    $this->travelTo('2027-03-01 09:00:00');
    config(['files.root' => sys_get_temp_dir().'/firm-export-'.Str::uuid7()]);
    FileFixtures::bindRetention();
    Queue::fake([ScanFileObject::class, RenderHandoverPdf::class, RenderPaperPdf::class, EraseTurnLog::class, DeleteErasedContent::class]);
    app()->instance(ObjectStore::class, new MemoryObjectStore);
    $this->scene = Appointments::scene();
    $this->company = $this->scene->company;
    $this->run = function (object $action): array {
        $result = CompanyActions::run($this->company, $action, actor: $this->scene->tradesman());
        expect($result->ok())->toBeTrue($action::class.': '.$result->reason);

        return $result->data;
    };
    /** @return array<string, string> jméno => obsah archivu, který zapíše jediná část */
    $this->archive = function (string $part, ?string $company = null): array {
        $company ??= $this->company->id;
        $export = (string) Str::uuid7();
        $store = app(ArchiveStore::class);
        $archive = $store->begin($company, $export);
        app($part)->write(Actor::system($company), $archive);
        $store->publish($company, $export, $archive, now()->addDay());
        $zip = new ZipArchive;
        expect($zip->open((string) $store->find($company, $export), ZipArchive::CHECKCONS))->toBeTrue();
        $entries = [];
        for ($i = 0; $i < $zip->numFiles; $i++) {
            $entries[(string) $zip->getNameIndex($i)] = (string) $zip->getFromIndex($i);
        }

        return $entries;
    };
    $this->records = fn (string $part, string $file): array => json_decode(($this->archive)($part)[$file], true, flags: JSON_THROW_ON_ERROR);
    $this->say = fn (string $text) => expect(Conversations::append($this->scene->tradesman(), $this->scene->workerId, 'text_user', ['text' => $text])->ok())->toBeTrue();
    /** Protokol zakázky scény; podepsaný zákazníkem, když `$signed`. */
    $this->protocol = function (string $work, bool $signed): string {
        $id = ($this->run)(new DraftHandoverProtocol($this->scene->jobId, new HandoverContent($work, 'Spára u vany se dodělá.', [])))['protocol_id'];
        if ($signed) {
            $signature = app(Files::class)->storeTrusted(Actor::system($this->company->id), FileFixtures::stream(FileFixtures::png('podpis')), 'job', $this->scene->jobId, HandoverSignatureRetention::NAME);
            ($this->run)(new SignHandoverProtocol($id, 1, $signature));
        }

        return $id;
    };
    $this->paper = fn (string $title): string => ($this->run)(new CreatePaper($this->scene->jobId, null, $title, [['type' => 'paragraph', 'slots' => ['text' => 'Záruka 24 měsíců.']]]))['paper_id'];
    $this->render = fn (string $paper, int $number, string $format = 'pdf') => app()->call([new RenderPaperPdf($this->company->id, $paper, $number, $format), 'handle']);
});

afterEach(fn () => File::deleteDirectory(config('files.root')));

it('údaje firmy: jeden záznam s pracovní dobou, členem a jeho výchozím místem', function () {
    ($this->run)(new SetHomeBase(new HomeBase('Dílna, Beroun'), 1));

    $records = ($this->records)(CompanyProfilePart::class, 'company.json');

    expect($records)->toHaveCount(1)
        ->and($records[0])->toMatchArray([
            'address' => "companies/{$this->company->id}", 'name' => $this->company->name, 'vat_payer' => false, 'price_basis' => null,
            'timezone' => 'Europe/Prague', 'bank_accounts' => [], 'survey_minutes' => Appointments::SURVEY_MINUTES,
        ])
        ->and(array_keys($records[0]['working_hours']))->toBe([1, 2, 3, 4, 5])
        ->and($records[0]['members'])->toHaveCount(1)
        ->and($records[0]['members'][0])->toMatchArray(['home_base' => 'Dílna, Beroun', 'working_hours' => null]);
});

it('rozhovor: slova řemeslníka, odpověď a blok v pořadí, bez přemýšlení; přes hranici stránky každý jednou', function () {
    ($this->say)('Kdy mám volno?');
    $bara = $this->scene->assistantFor();
    Conversations::append($bara, $this->scene->workerId, 'block', Conversations::block());
    Conversations::append($bara, $this->scene->workerId, 'text_assistant', ['text' => 'Ve čtvrtek.', 'thinking' => ['text' => 'Dívám se do kalendáře.', 'duration_ms' => 10]]);

    $entries = ($this->records)(ConversationPart::class, 'conversation.json');
    expect(array_map(fn (array $entry) => [$entry['written_by'], $entry['text'], $entry['block']['type'] ?? null], $entries))->toBe([
        ['tradesman', 'Kdy mám volno?', null], ['assistant', null, 'free_time'], ['assistant', 'Ve čtvrtek.', null],
    ])->and(array_keys($entries[0]))->toBe(['address', 'written_by', 'text', 'block', 'file_id', 'created_at'])
        ->and($entries[0]['created_at'])->toBe('2027-03-01T10:00:00+01:00');

    Conversations::assistantTexts($this->company, $this->scene->workerId, RecordsFile::CHUNK);
    $texts = array_column(($this->records)(ConversationPart::class, 'conversation.json'), 'text');
    expect(array_slice($texts, 3))->toBe(array_map(fn (int $i) => "Hotovo {$i}.", range(1, RecordsFile::CHUNK)));
});

it('rozhovor je v exportu, jen dokud je ve firmě jediný aktivní člen', function () {
    ($this->say)('Jen mezi námi.');
    expect(($this->records)(ConversationPart::class, 'conversation.json'))->toHaveCount(1);

    Companies::addMember($this->company, Companies::user());

    expect(($this->archive)(ConversationPart::class))->toBe(['conversation.json' => "[]\n"]);
});

it('vymazaný člověk: tahy, ve kterých s ním Bára pracovala, v exportu nejsou, ostatní zůstanou', function () {
    TradesmanTurns::install();
    BlindFake::knows($this->scene->customerId, 'záznam z přípravy testu; v rozhovoru ho Bára má z hledání, test ten krok vynechává');
    TradesmanTurns::ask($this->scene, 'Co víš o Horákové z Lipové?', [
        Reply::withToolCall(GetRecordTool::NAME, ['address' => "people/{$this->scene->customerId}"]), Reply::withText('Horáková má psa.'),
    ]);
    Turns::drainEvents();
    // Až po tahu: věta před ním by byla jeho vstupem a výmaz by ji smazal s ním.
    ($this->say)('Dnes nepřijdu.');
    expect(($this->archive)(ConversationPart::class)['conversation.json'])->toContain('Horáková má psa.', 'Co víš o Horákové');

    ($this->run)(new ErasePerson($this->scene->customerId));

    // Po vymazaných záznamech nezůstane ani prázdné místo.
    expect(array_column(($this->records)(ConversationPart::class, 'conversation.json'), 'text'))->toBe(['Dnes nepřijdu.']);
});

it('protokoly: podepsaný se záznamem a PDF, i po výmazu zákazníka; rozepsaný jen v záznamech a po výmazu nikde', function () {
    $signed = ($this->protocol)('Obklad koupelny.', signed: true);
    $draft = ($this->protocol)('Nová baterie.', signed: false);

    $entries = ($this->archive)(HandoverProtocolsPart::class);
    expect(array_keys($entries))->toBe(['handover_protocols.json', 'missing.txt'])
        ->and($entries['missing.txt'])->toContain("handover_protocols/{$signed}.pdf: ".HandoverProtocolsPart::PDF_MISSING)->not->toContain($draft);

    app()->call([new RenderHandoverPdf($this->company->id, $signed), 'handle']);
    $entries = ($this->archive)(HandoverProtocolsPart::class);
    expect(array_keys($entries))->toBe(['handover_protocols.json', "handover_protocols/{$signed}.pdf"])
        ->and($entries["handover_protocols/{$signed}.pdf"])->toStartWith('%PDF')
        ->and(json_decode($entries['handover_protocols.json'], true)[0])->toBe([
            'address' => "handover_protocols/{$signed}", 'job' => "jobs/{$this->scene->jobId}", 'work' => 'Obklad koupelny.', 'reservations' => 'Spára u vany se dodělá.',
            'photo_file_ids' => [], 'signed_at' => '2027-03-01T10:00:00+01:00', 'created_at' => '2027-03-01T10:00:00+01:00',
        ])
        ->and(json_decode($entries['handover_protocols.json'], true)[1])->toMatchArray(['address' => "handover_protocols/{$draft}", 'signed_at' => null]);

    ($this->run)(new ErasePerson($this->scene->customerId));

    $after = ($this->archive)(HandoverProtocolsPart::class);
    expect(array_keys($after))->toBe(array_keys($entries))
        ->and(array_column(json_decode($after['handover_protocols.json'], true), 'address'))->toBe(["handover_protocols/{$signed}"]);
});

it('dokumenty: všechny verze, PDF a vyžádaný Word; ve výčtu jen poslední verze bez PDF, zahozený nikde', function () {
    $paper = ($this->paper)('Záruční list');
    ($this->run)(new EditPaper($paper, 1, title: 'Záruka'));
    $discarded = ($this->paper)('Omyl');
    ($this->run)(new DiscardPaper($discarded, 1));

    $entries = ($this->archive)(PapersPart::class);
    expect(array_keys($entries))->toBe(['papers.json', 'missing.txt'])
        ->and($entries['missing.txt'])->toContain("papers/{$paper}-2.pdf: ".PapersPart::FILE_MISSING)->not->toContain("{$paper}-1")->not->toContain('docx')->not->toContain($discarded);

    ($this->render)($paper, 2);
    ($this->render)($paper, 2, 'docx');
    $entries = ($this->archive)(PapersPart::class);

    expect(array_keys($entries))->toEqualCanonicalizing(['papers.json', "papers/{$paper}-2.pdf", "papers/{$paper}-2.docx"])
        ->and($entries["papers/{$paper}-2.pdf"])->toStartWith('%PDF')->and($entries["papers/{$paper}-2.docx"])->toStartWith('PK');
    $records = json_decode($entries['papers.json'], true);
    expect($records)->toHaveCount(1)
        ->and($records[0])->toMatchArray(['address' => "papers/{$paper}", 'job' => "jobs/{$this->scene->jobId}", 'person' => null, 'state' => 'draft', 'signed_at' => null])
        ->and(array_column($records[0]['versions'], 'title', 'number'))->toBe([1 => 'Záruční list', 2 => 'Záruka'])
        ->and($records[0]['versions'][1]['blocks'][0]['slots']['text'])->toBe('Záruka 24 měsíců.');
});

it('dokumenty vymazaného zákazníka: nepodepsaný v exportu není, podepsaný zůstává i s PDF', function () {
    $draft = ($this->paper)('Nabídka údržby');
    $signed = ($this->paper)('Smlouva');
    ($this->render)($draft, 1);
    ($this->render)($signed, 1);
    // Podepisování dokumentů přidá #2289, zamčení je zatím jen stav v databázi.
    ($this->run)(new RunStatement('update papers set locked_at = now(), signed_at = now(), version = version + 1 where id = ?', [$signed]));

    ($this->run)(new ErasePerson($this->scene->customerId));

    $entries = ($this->archive)(PapersPart::class);
    expect(array_keys($entries))->toBe(['papers.json', "papers/{$signed}-1.pdf"])
        ->and(array_column(json_decode($entries['papers.json'], true), 'state', 'address'))->toBe(["papers/{$signed}" => 'signed']);
});

it('cizí firma: její rozhovor, protokoly, dokumenty ani údaje v exportu nejsou', function () {
    ($this->say)('Kdy mám volno?');
    ($this->protocol)('Obklad koupelny.', signed: true);
    ($this->paper)('Záruční list');
    $other = Companies::create('Novák instalace');
    Companies::addMember($other, Companies::user());

    expect(($this->archive)(ConversationPart::class, $other->id))->toBe(['conversation.json' => "[]\n"])
        ->and(($this->archive)(HandoverProtocolsPart::class, $other->id))->toBe(['handover_protocols.json' => "[]\n"])
        ->and(($this->archive)(PapersPart::class, $other->id))->toBe(['papers.json' => "[]\n"])
        ->and(array_column(json_decode(($this->archive)(CompanyProfilePart::class, $other->id)['company.json'], true), 'name'))->toBe(['Novák instalace']);
});
