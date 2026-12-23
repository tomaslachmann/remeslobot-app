<?php

use App\Domain\Actions\ActionContext;
use App\Domain\Actions\Actor;
use App\Domain\Actions\Rejection;
use App\Domain\Assistant\Replies\HandoffTemplate;
use App\Domain\Company\Company;
use App\Domain\Conversation\Kinds\FileUser\ConversationFileRetention;
use App\Domain\Costs\Actions\RecordCost;
use App\Domain\Costs\CostOrigin;
use App\Domain\Documents\Files\Retention\DocumentRetention;
use App\Domain\Files\FileRejected;
use App\Domain\Files\Files;
use App\Domain\Files\Internal\Jobs\DeleteErasedContent;
use App\Domain\Files\Internal\Jobs\ScanFileObject;
use App\Domain\Files\Internal\Storage\ObjectMissing;
use App\Domain\Files\Internal\Storage\ObjectStore;
use App\Domain\Files\Internal\Storage\StorageKey;
use App\Domain\HandoverProtocols\Actions\DraftHandoverProtocol;
use App\Domain\HandoverProtocols\Actions\SignHandoverProtocol;
use App\Domain\HandoverProtocols\Content\HandoverContent;
use App\Domain\HandoverProtocols\Signing\HandoverSignatureRetention;
use App\Domain\People\Actions\ErasePerson;
use App\Domain\People\Erasure\ErasureStep;
use App\Domain\People\Erasure\ErasureSteps;
use App\Domain\People\Merge\UnmergedPerson;
use App\Domain\People\Person;
use App\Domain\Quotes\Actions\CreateQuote;
use App\Domain\Quotes\Actions\RecordQuoteRender;
use App\Domain\Quotes\Actions\SendQuote;
use App\Domain\Quotes\Files\Retention\QuotePdfRetention;
use App\Domain\Quotes\Pdf\RenderQuotePdf;
use App\Domain\Rooms\InitiatedBy;
use App\Support\Tenancy\CompanyContext;
use App\Support\Tenancy\Connections;
use Illuminate\Database\Connection;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Str;
use Tests\Support\AppProcess;
use Tests\Support\CleanDatabase;
use Tests\Support\Companies;
use Tests\Support\CompanyActions;
use Tests\Support\Documents\DocumentDrafts;
use Tests\Support\Files\FileFixtures;
use Tests\Support\Files\MemoryObjectStore;
use Tests\Support\Jobs;
use Tests\Support\Outbound;
use Tests\Support\People;
use Tests\Support\Quotes;
use Tests\Support\Rooms;

/*
 * Výmaz souborů člověka i s obsahem v úložišti (#1569) přes `ErasePerson` (šev 1).
 *
 * | Soubor | Po výmazu |
 * |---|---|
 * | o člověku, o sloučeném do něj, ze zprávy v jeho místnosti | smazaný i s obsahem, i když ho retenční třída jinak nemaže |
 * | z jeho zprávy v místnosti jiného zákazníka a z odpovědi na ni | smazaný i s obsahem; nový soubor k té zprávě se odmítne `person_erased` |
 * | soubor zakázky, který jeho třída dovolí smazat (podpis bez podepsaného protokolu) | smazaný i s obsahem |
 * | fotka ze zprávy v zahozeném konceptu protokolu | smazaná i s obsahem |
 * | podpis a fotka podepsaného protokolu, účtenka u nákladu, PDF odeslané nabídky a dokladu, soubor zakázky, který jeho třída drží | beze změny |
 * | jiného zákazníka (i s týmž obsahem), firmy, jiné firmy | beze změny |
 * | úložiště hned po výmazu nefunguje | obsah smaže obnova `files:recover` |
 * | soubor se právě ukládá (obsah už je v úložišti, vazba ještě ne hotová) | uložení skončí `person_erased`, nezůstane soubor ani obsah |
 * | výmaz odmítl jiný krok nebo přiložený soubor | nic se nesmaže, ani obsah |
 * | soubor ke zprávě se ukládá, když začne výmaz | výmaz počká a soubor smaže |
 * | soubor ke zprávě se ukládá, zatímco ji výmaz maže | uložení počká a skončí 404 |
 * | jiný zákazník nahrává týž obsah, zatímco ho výmaz posílá do výmazu | počká a dostane „hned zopakovat“, vazba na mazaný obsah nevznikne |
 */

uses(CleanDatabase::class);

beforeEach(function () {
    FileFixtures::bindRetention();
    Queue::fake([ScanFileObject::class]);
    app()->instance(ObjectStore::class, new MemoryObjectStore);
    [$this->company, $this->other] = Companies::two();
    $this->erased = People::create($this->company, 'Jana Horáková', '+420777000111');
    $this->neighbour = People::create($this->company, 'Petr Soused', '+420777000222');
    $this->store = fn (string $type, string $id, string $content, string $retention = ConversationFileRetention::NAME, ?Company $company = null): string => app(Files::class)
        ->storeTrusted(Actor::system(($company ?? $this->company)->id), FileFixtures::stream(FileFixtures::png($content)), $type, $id, $retention);
    $this->erase = fn () => CompanyActions::run($this->company, new ErasePerson($this->erased));
    $this->files = fn (?Company $company = null): array => CompanyContext::run(($company ?? $this->company)->id, fn () => DB::table('files')->orderBy('id')->pluck('id')->all());
});

afterEach(fn () => Outbound::resetClock());

/** Akce `$argv[2]` nad člověkem nebo subjektem `$argv[4]` typu `$argv[3]`. */
const FILE_ERASURE_SCRIPT = <<<'PHP'
    Illuminate\Support\Facades\DB::statement("set application_name = 'file_erasure_test'");
    $action = match ($argv[2]) {
        'erase' => new App\Domain\People\Actions\ErasePerson($argv[4]),
        'reserve' => new App\Domain\Files\Internal\Actions\ReserveFile(hash('sha256', 'fotka'), 'image/png', 5, $argv[3], $argv[4], App\Domain\Conversation\Kinds\FileUser\ConversationFileRetention::NAME, App\Domain\Files\Origin::Incoming),
    };
    try {
        $result = app(App\Domain\Actions\Actions::class)->run(App\Domain\Actions\Actor::system($argv[1]), $action);
        echo json_encode(['ok' => $result->ok(), 'code' => $result->data['code'] ?? null]);
    } catch (Illuminate\Database\Eloquent\ModelNotFoundException) {
        echo json_encode(['ok' => false, 'code' => 'not_found']);
    }
    PHP;

/**
 * Spustí akci, dokud `$hold` drží zámky z jiné transakce, ověří, že na ně čeká, a po commitu vrátí její výsledek.
 *
 * @return array{ok: bool, code: string|null}
 */
function fileErasureRace(string $companyId, string $action, string $type, string $id, Closure $hold): array
{
    $owner = DB::connection(Connections::OWNER);
    $owner->beginTransaction();
    try {
        $hold($owner);
        $process = AppProcess::start(FILE_ERASURE_SCRIPT, [$companyId, $action, $type, $id]);
        AppProcess::waitUntilBlocked('file_erasure_test', 1, [$process], seconds: 30);
        $owner->commit();
    } finally {
        if ($owner->transactionLevel() > 0) {
            $owner->rollBack();
        }
    }
    $process->wait();
    expect($process->isSuccessful())->toBeTrue(AppProcess::output($process));

    return json_decode($process->getOutput(), true, flags: JSON_THROW_ON_ERROR);
}

/** Uložený obsah „fotka“ a soubor subjektu, jak je zapíše `ReserveFile` a `FinishFile`; vrátí ID obsahu. */
function erasureContent(Connection $owner, string $companyId, string $type, string $subjectId): string
{
    $sha = hash('sha256', 'fotka');
    $object = (string) Str::uuid7();
    $times = ['created_at' => now(), 'updated_at' => now()];
    $owner->table('file_objects')->insert([
        'id' => $object, 'company_id' => $companyId, 'sha256' => $sha, 'mime' => 'image/png', 'size' => 5, 'status' => 'ready', 'scan_status' => 'clean',
        'storage_key' => $companyId.'/'.substr($sha, 0, 2).'/'.substr($sha, 2, 2).'/'.$sha, ...$times,
    ]);
    $owner->table('files')->insert([
        'id' => (string) Str::uuid7(), 'company_id' => $companyId, 'object_id' => $object, 'subject_type' => $type, 'subject_id' => $subjectId,
        'retention_class' => ConversationFileRetention::NAME, 'origin' => 'incoming', 'announced' => true, ...$times,
    ]);

    return $object;
}

/** Leží obsah v úložišti firmy? */
function erasureStored(Company $company, string $content): bool
{
    try {
        fclose(app(ObjectStore::class)->get(StorageKey::for($company->id, hash('sha256', FileFixtures::png($content)))));

        return true;
    } catch (ObjectMissing) {
        return false;
    }
}

it('soubory člověka, sloučeného a jeho zpráv zmizí i z úložiště, cizí zůstanou', function () {
    $merged = People::create($this->company, 'J. Horáková', '+420777000444');
    ($this->store)('person', $merged, 'sloučený');
    People::merge($this->company, $merged, $this->erased);
    ($this->store)('person', $this->erased, 'člověk');
    ($this->store)('message', (string) Rooms::sms($this->company, '+420777000111', 'Posílám fotku.')->messageId, 'zpráva');
    ($this->store)('person', $this->erased, 'společný');
    $kept = [
        ($this->store)('person', $this->neighbour, 'společný'),
        ($this->store)('message', (string) Rooms::sms($this->company, '+420777000222', 'Chci plot.')->messageId, 'plot'),
        ($this->store)('company', $this->company->id, 'firma'),
    ];
    $foreign = ($this->store)('person', People::create($this->other, 'Jana Horáková', '+420777000111'), 'člověk', company: $this->other);

    expect(($this->erase)()->ok())->toBeTrue();

    expect(($this->files)())->toEqualCanonicalizing($kept)
        ->and(($this->files)($this->other))->toBe([$foreign])
        ->and(array_map(fn (string $content) => erasureStored($this->company, $content), ['sloučený', 'člověk', 'zpráva']))->toBe([false, false, false])
        ->and(array_map(fn (string $content) => erasureStored($this->company, $content), ['společný', 'plot', 'firma']))->toBe([true, true, true])
        ->and(erasureStored($this->other, 'člověk'))->toBeTrue()
        ->and(CompanyActions::count($this->company, 'file_objects'))->toBe(3)
        ->and(CompanyActions::events($this->company, 'file.deleted'))->toHaveCount(4);
});

it('z místnosti jiného zákazníka zmizí jen soubor vymazaného a nový se k jeho zprávě neuloží', function () {
    Outbound::at('2026-11-03 10:00');
    $own = (string) Rooms::sms($this->company, '+420777000222', 'Chci plot.')->messageId;
    $contact = (string) Rooms::sms($this->company, '+420777000111', 'Klíče mám já.', roomPersonId: $this->neighbour)->messageId;
    $deleted = (string) Rooms::sms($this->company, '+420777000111', 'A ještě za sebe.')->messageId;
    $kept = ($this->store)('message', $own, 'plot');
    ($this->store)('message', $contact, 'klíče');
    $reply = Outbound::queued($this->company, Outbound::send($this->company, (string) Rooms::message($this->company, $contact)->room_id, new HandoffTemplate, InitiatedBy::Reply, $contact));
    ($this->store)('message', $reply->id, 'odpověď');

    expect(($this->erase)()->ok())->toBeTrue()
        ->and(($this->files)())->toBe([$kept])
        ->and(erasureStored($this->company, 'klíče'))->toBeFalse()
        ->and(erasureStored($this->company, 'odpověď'))->toBeFalse()
        ->and(erasureStored($this->company, 'plot'))->toBeTrue();
    try {
        ($this->store)('message', $contact, 'pozdě');
        $code = null;
    } catch (FileRejected $rejection) {
        $code = $rejection->reasonCode;
    }
    expect($code)->toBe(UnmergedPerson::ERASED)
        ->and(fn () => ($this->store)('message', $deleted, 'pozdě'))->toThrow(ModelNotFoundException::class)
        ->and(($this->files)())->toBe([$kept]);
});

it('ze zakázky zmizí nepoužitý podpis a co třída dovolí, podepsaný protokol a co drží retenční třída zůstanou', function () {
    $job = Jobs::create($this->company, $this->erased);
    $member = Companies::user();
    Companies::addMember($this->company, $member);
    $photo = ($this->store)('message', (string) Rooms::sms($this->company, '+420777000111', 'Takhle to vypadá.')->messageId, 'v protokolu');
    $signature = ($this->store)('job', $job, 'podpis', HandoverSignatureRetention::NAME);
    $held = ($this->store)('job', $job, 'drží třída');
    ($this->store)('job', $job, 'fotka', 'communication');
    ($this->store)('job', $job, 'jiný podpis', HandoverSignatureRetention::NAME);
    $neighbours = ($this->store)('job', Jobs::create($this->company, $this->neighbour), 'fotka souseda', 'communication');
    $run = fn ($action) => CompanyActions::run($this->company, $action, actor: Actor::tradesman($this->company->id, (string) $member->id));
    $protocol = $run(new DraftHandoverProtocol($job, new HandoverContent('Obklad koupelny.', null, [$photo])))->data['protocol_id'];
    expect($run(new SignHandoverProtocol($protocol, 1, $signature))->ok())->toBeTrue();

    expect(($this->erase)()->ok())->toBeTrue()
        ->and(($this->files)())->toEqualCanonicalizing([$photo, $signature, $held, $neighbours])
        ->and(array_map(fn (string $content) => erasureStored($this->company, $content), ['v protokolu', 'podpis', 'drží třída', 'fotka souseda']))->toBe([true, true, true, true])
        ->and(array_map(fn (string $content) => erasureStored($this->company, $content), ['fotka', 'jiný podpis']))->toBe([false, false]);
});

it('zmizí fotka zahozeného konceptu protokolu, účtenka u nákladu a PDF nabídky a dokladu zůstanou', function () {
    Queue::fake([ScanFileObject::class, RenderQuotePdf::class]);
    $photo = fn (string $content): string => ($this->store)('message', (string) Rooms::sms($this->company, '+420777000111', $content)->messageId, $content);
    $job = Jobs::create($this->company, $this->erased);
    expect(CompanyActions::run($this->company, new DraftHandoverProtocol($job, new HandoverContent('Obklad.', null, [$photo('koncept')])))->ok())->toBeTrue();
    $receipt = $photo('účtenka');
    expect(CompanyActions::run($this->company, new RecordCost(CostOrigin::ReceiptPhoto, $receipt, $job, 'Hornbach', '2026-11-02', 50000, 'CZK', null, []))->ok())->toBeTrue();
    $quote = (string) CompanyActions::run($this->company, new CreateQuote($job, Quotes::content()))->data['quote_id'];
    expect(Quotes::run($this->company, SendQuote::direct($quote, 1))->ok())->toBeTrue();
    $pdf = ($this->store)('job', $job, 'nabídka', QuotePdfRetention::NAME);
    $sha = hash('sha256', FileFixtures::png('nabídka'));
    expect(CompanyActions::run($this->company, new RecordQuoteRender(Quotes::revision($this->company, $quote)->id, $pdf, $sha, '1', '1'))->ok())->toBeTrue();
    $invoice = ($this->store)('document', DocumentDrafts::create($this->company, job: $job), 'doklad', DocumentRetention::NAME);

    $erased = ($this->erase)();

    expect($erased->ok())->toBeTrue($erased->reason ?? '')
        ->and(($this->files)())->toEqualCanonicalizing([$receipt, $pdf, $invoice])
        ->and(array_map(fn (string $content) => erasureStored($this->company, $content), ['koncept', 'účtenka', 'nabídka', 'doklad']))->toBe([false, true, true, true]);
});

it('výmaz uprostřed ukládání: uložení skončí person_erased a obsah v úložišti nezůstane', function () {
    $message = (string) Rooms::sms($this->company, '+420777000111', 'Posílám fotku.')->messageId;
    $memory = new MemoryObjectStore;
    app()->instance(ObjectStore::class, new class($memory, $this->erase) implements ObjectStore
    {
        public function __construct(private readonly ObjectStore $store, private readonly Closure $afterPut) {}

        public function put(string $key, mixed $contents): void
        {
            $this->store->put($key, $contents);
            expect(($this->afterPut)()->ok())->toBeTrue();
        }

        public function get(string $key): mixed
        {
            return $this->store->get($key);
        }

        public function delete(string $key): void
        {
            $this->store->delete($key);
        }

        public function cleanupTemporaryFiles(int $olderThan, int $limit = 500): int
        {
            return 0;
        }
    });
    $code = null;
    try {
        ($this->store)('message', $message, 'zpráva');
    } catch (FileRejected $rejection) {
        $code = $rejection->reasonCode;
    }

    expect($code)->toBe(UnmergedPerson::ERASED)
        ->and(($this->files)())->toBe([])
        ->and(erasureStored($this->company, 'zpráva'))->toBeFalse()
        ->and(CompanyActions::count($this->company, 'file_objects'))->toBe(0);
});

it('obsah, který se po výmazu nestihl smazat, smaže obnova', function () {
    Queue::fake([ScanFileObject::class, DeleteErasedContent::class]);
    ($this->store)('person', $this->erased, 'člověk');

    expect(($this->erase)()->ok())->toBeTrue()
        ->and(($this->files)())->toBe([])
        ->and(erasureStored($this->company, 'člověk'))->toBeTrue();
    Queue::assertPushed(DeleteErasedContent::class, 1);

    $this->travel(20)->minutes();
    $this->artisan('files:recover')->assertSuccessful();

    expect(erasureStored($this->company, 'člověk'))->toBeFalse()
        ->and(CompanyActions::count($this->company, 'file_objects'))->toBe(0);
});

it('odmítnutý výmaz nesmaže soubor ani obsah', function () {
    $file = ($this->store)('person', $this->erased, 'člověk');
    $refusing = new class implements ErasureStep
    {
        public function name(): string
        {
            return 'refusing';
        }

        public function erase(ActionContext $context, Person $person, array $personIds): void
        {
            throw new Rejection('refused', 'Teď ne.');
        }
    };
    app()->instance(ErasureSteps::class, new ErasureSteps([...app(ErasureSteps::class)->all(), $refusing]));

    expect(($this->erase)()->rejectionCode(''))->toBe('refused')
        ->and(($this->files)())->toBe([$file])
        ->and(erasureStored($this->company, 'člověk'))->toBeTrue();
});

it('soubor přiložený ke zprávě, kterou výmaz nechává, výmaz odmítne celý', function () {
    $file = ($this->store)('person', $this->erased, 'člověk');
    app(Files::class)->attach(Actor::system($this->company->id), (string) Rooms::sms($this->company, '+420777000222', 'Chci plot.')->messageId, $file);

    expect(($this->erase)()->rejectionCode(''))->toBe(FileRejected::FILE_ATTACHED)
        ->and(($this->files)())->toBe([$file])
        ->and(erasureStored($this->company, 'člověk'))->toBeTrue();
});

it('soubor, který se ke zprávě ukládal při začátku výmazu, výmaz smaže', function () {
    $message = (string) Rooms::sms($this->company, '+420777000111', 'Posílám fotku.')->messageId;
    $result = fileErasureRace($this->company->id, 'erase', 'person', $this->erased, function (Connection $owner) use ($message): void {
        $owner->select('select id from room_messages where id = ? for share', [$message]);
        erasureContent($owner, $this->company->id, 'message', $message);
    });

    expect($result)->toBe(['ok' => true, 'code' => null])
        ->and(($this->files)())->toBe([]);
});

it('soubor ke zprávě, kterou výmaz právě maže, se neuloží', function () {
    $message = (string) Rooms::sms($this->company, '+420777000111', 'Posílám fotku.')->messageId;
    $result = fileErasureRace($this->company->id, 'reserve', 'message', $message, function (Connection $owner) use ($message): void {
        $owner->table('room_messages')->where('id', $message)->delete();
    });

    expect($result)->toBe(['ok' => false, 'code' => 'not_found'])
        ->and(($this->files)())->toBe([]);
});

it('týž obsah jiného zákazníka se nenaváže na obsah, který výmaz právě posílá do výmazu', function () {
    $object = erasureContent(DB::connection(Connections::OWNER), $this->company->id, 'person', $this->erased);

    $result = fileErasureRace($this->company->id, 'reserve', 'person', $this->neighbour, function (Connection $owner) use ($object): void {
        $file = $owner->table('files')->where('object_id', $object)->value('id');
        $owner->select('select id from file_objects where id = ? for update', [$object]);
        $owner->table('files')->where('id', $file)->delete();
        $owner->table('file_objects')->where('id', $object)->update(['status' => 'deleting', 'deleted_file_id' => $file]);
    });

    expect($result)->toBe(['ok' => false, 'code' => FileRejected::DELETION_PENDING])
        ->and(($this->files)())->toBe([]);
});
