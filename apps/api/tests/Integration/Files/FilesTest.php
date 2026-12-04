<?php

use App\Domain\Actions\Action;
use App\Domain\Actions\ActionContext;
use App\Domain\Actions\Actions;
use App\Domain\Actions\Actor;
use App\Domain\Actions\Risk\Free\Free;
use App\Domain\Files\FileRejected;
use App\Domain\Files\Files;
use App\Domain\Files\FilesServiceProvider;
use App\Domain\Files\Internal\Jobs\ScanFileObject;
use App\Domain\Files\Internal\Storage\ObjectMissing;
use App\Domain\Files\Internal\Storage\ObjectStore;
use App\Domain\Files\Retention\RetentionClasses;
use App\Domain\Files\ScanStatus;
use App\Support\Tenancy\CompanyContext;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;
use Tests\Support\CleanDatabase;
use Tests\Support\Companies;
use Tests\Support\Files\FailingObjectStore;
use Tests\Support\Files\FileFixtures;
use Tests\Support\Files\MemoryObjectStore;
use Tests\Support\Files\Retention\UndecidedRetention;
use Tests\Support\People;
use Tests\Support\Rooms;

uses(CleanDatabase::class);

beforeEach(function () {
    FileFixtures::bindRetention();
    // Výsledek kontroly zapisují tyto testy ručně; skutečnou kontrolu ve frontě testuje VirusScanTest.
    Queue::fake([ScanFileObject::class]);
});

it('ukládá jednou, čte jen vlastní firmě a při poslední vazbě smaže objekt', function (string $adapter) {
    if ($adapter === 'memory') {
        app()->instance(ObjectStore::class, new MemoryObjectStore);
    }
    [$first, $second] = Companies::two();
    $files = app(Files::class);
    $actor = Actor::system($first->id);
    $user = Companies::user();
    Companies::addMember($first, $user);
    $reader = Actor::tradesman($first->id, $user->id);
    $subject = People::create($first, 'První', '+420777123456');
    $one = $files->storeTrusted($actor, FileFixtures::stream(FileFixtures::png()), 'person', $subject, 'communication');
    $again = $files->storeTrusted($actor, FileFixtures::stream(FileFixtures::png()), 'person', $subject, 'communication');
    $anotherPerson = People::create($first, 'Druhý', '+420777654321');
    $another = $files->storeTrusted($actor, FileFixtures::stream(FileFixtures::png()), 'person', $anotherPerson, 'communication');
    $stored = CompanyContext::run($first->id, fn () => DB::table('file_objects')->first());

    expect($again)->toBe($one)->and($another)->not->toBe($one)
        ->and(FileFixtures::contents($files->read($reader, $one)))->toBe(FileFixtures::png())
        ->and($stored->sha256)->toBe(hash('sha256', FileFixtures::png()))
        ->and($stored->mime)->toBe('image/png')
        ->and($stored->storage_key)->toStartWith($first->id.'/')
        ->and(fn () => $files->read(Actor::tradesman($second->id, $user->id), $one))->toThrow(ModelNotFoundException::class);
    expect(fn () => $files->delete(Actor::assistant($first->id), $one))->toThrow(LogicException::class, 'jen systémový proces');
    $files->delete($actor, $one);
    expect(FileFixtures::contents($files->read($reader, $another)))->toBe(FileFixtures::png());
    $files->delete($actor, $another);
    expect(CompanyContext::run($first->id, fn () => DB::table('file_objects')->count()))->toBe(0)
        ->and(fn () => app(ObjectStore::class)->get($stored->storage_key))->toThrow(ObjectMissing::class);
})->with(['memory', 'disk']);

it('příchozí obsah je v karanténě a zpráva smí mít jen přílohu téže firmy', function () {
    app()->instance(ObjectStore::class, new MemoryObjectStore);
    [$first, $second] = Companies::two();
    $files = app(Files::class);
    $user = Companies::user();
    Companies::addMember($first, $user);
    $reader = Actor::tradesman($first->id, $user->id);
    $message = Rooms::sms($first, '777123456');
    $subject = People::create($first, 'První', '+420777654321');
    $otherSubject = People::create($second, 'Druhý', '+420777111222');
    $file = $files->storeIncoming(Actor::system($first->id), FileFixtures::stream(FileFixtures::png('inbound')), 'person', $subject, 'communication');
    $foreign = $files->storeTrusted(Actor::system($second->id), FileFixtures::stream(FileFixtures::png('foreign')), 'person', $otherSubject, 'communication');

    expect(fn () => $files->read($reader, $file))->toThrow(ModelNotFoundException::class)
        ->and(fn () => $files->storeTrusted(Actor::system($first->id), FileFixtures::stream(FileFixtures::png('wrong')), 'person', $otherSubject, 'communication'))->toThrow(ModelNotFoundException::class);
    $attachment = $files->attach(Actor::system($first->id), $message->messageId, $file);
    expect($files->attach(Actor::system($first->id), $message->messageId, $file))->toBe($attachment)
        ->and(fn () => $files->attach(Actor::system($first->id), $message->messageId, $foreign))->toThrow(ModelNotFoundException::class);
    $files->recordScan(Actor::system($first->id), $file, ScanStatus::Clean);
    expect(FileFixtures::contents($files->read($reader, $file)))->toBe(FileFixtures::png('inbound'));
});

it('po selhání zápisu nebo výmazu lze operaci bezpečně zopakovat', function () {
    $store = new FailingObjectStore;
    app()->instance(ObjectStore::class, $store);
    [$company] = Companies::two();
    $files = app(Files::class);
    $actor = Actor::system($company->id);
    $user = Companies::user();
    Companies::addMember($company, $user);
    $reader = Actor::tradesman($company->id, $user->id);
    $subject = People::create($company, 'První', '+420777111222');
    $upload = fn () => $files->storeTrusted($actor, FileFixtures::stream(FileFixtures::png('recovery')), 'person', $subject, 'communication');
    $store->failPut = true;
    expect($upload)->toThrow(RuntimeException::class, 'Porucha zápisu');
    $pending = CompanyContext::run($company->id, fn () => DB::table('file_objects')->first());
    expect($pending->status)->toBe('pending');
    $store->failPut = false;
    $file = $upload();
    expect(FileFixtures::contents($files->read($reader, $file)))->toBe(FileFixtures::png('recovery'));

    $store->failDelete = true;
    expect(fn () => $files->delete($actor, $file))->toThrow(RuntimeException::class, 'Porucha výmazu');
    $deleting = CompanyContext::run($company->id, fn () => DB::table('file_objects')->first());
    expect($deleting->status)->toBe('deleting')->and(fn () => FileFixtures::contents($files->read($reader, $file)))->toThrow(ModelNotFoundException::class);
    $store->failDelete = false;
    $files->delete($actor, $file);
    expect(CompanyContext::run($company->id, fn () => DB::table('file_objects')->count()))->toBe(0);
});

it('retenční třídu záznamu nelze po vytvoření přepsat', function () {
    app()->instance(ObjectStore::class, new MemoryObjectStore);
    [$company] = Companies::two();
    $files = app(Files::class);
    $person = People::create($company, 'Jana', '+420777123456');
    $file = $files->storeTrusted(Actor::system($company->id), FileFixtures::stream(FileFixtures::png('retained')), 'person', $person, 'communication');
    $change = new class($file) implements Action, Free
    {
        public function __construct(public string $fileId) {}

        public function handle(ActionContext $context): array
        {
            DB::table('files')->where('id', $this->fileId)->update(['retention_class' => 'other']);

            return [];
        }
    };
    expect(fn () => app(Actions::class)->run(Actor::system($company->id), $change))
        ->toThrow(QueryException::class, 'Identitu souboru nelze měnit');
});

it('neznámou retenční třídu odmítne a nerozhodnutou nevymaže', function () {
    app()->tag([UndecidedRetention::class], FilesServiceProvider::RETENTION_CLASSES);
    app()->forgetInstance(RetentionClasses::class);
    app()->instance(ObjectStore::class, new MemoryObjectStore);
    [$company] = Companies::two();
    $person = People::create($company, 'Jana', '+420777123456');
    $actor = Actor::system($company->id);
    $files = app(Files::class);
    try {
        $files->storeTrusted($actor, FileFixtures::stream(FileFixtures::png()), 'person', $person, 'unknown');
        test()->fail('Neznámá třída musí být odmítnuta.');
    } catch (FileRejected $e) {
        expect($e->reasonCode)->toBe(FileRejected::UNKNOWN_RETENTION);
    }
    $file = $files->storeTrusted($actor, FileFixtures::stream(FileFixtures::png()), 'person', $person, 'undecided');
    try {
        $files->delete($actor, $file);
        test()->fail('Nerozhodnutou třídu nelze vymazat.');
    } catch (FileRejected $e) {
        expect($e->reasonCode)->toBe(FileRejected::RETENTION_UNDECIDED)
            ->and(CompanyContext::run($company->id, fn () => DB::table('files')->where('id', $file)->exists()))->toBeTrue();
    }
});

it('zavirovaný soubor zůstane skrytý a výsledek kontroly nelze přepsat', function () {
    app()->instance(ObjectStore::class, new MemoryObjectStore);
    [$company] = Companies::two();
    $user = Companies::user();
    Companies::addMember($company, $user);
    $reader = Actor::tradesman($company->id, $user->id);
    $person = People::create($company, 'Jana', '+420777123456');
    $actor = Actor::system($company->id);
    $files = app(Files::class);
    $file = $files->storeIncoming($actor, FileFixtures::stream(FileFixtures::png('infected')), 'person', $person, 'communication');
    $files->recordScan($actor, $file, ScanStatus::Infected);
    expect(fn () => $files->read($reader, $file))->toThrow(ModelNotFoundException::class)
        ->and(fn () => $files->recordScan($actor, $file, ScanStatus::Clean))->toThrow(FileRejected::class, 'nelze přepsat');
});

it('příchozí obsah sdílí čistý verdikt již známého systémového objektu', function () {
    app()->instance(ObjectStore::class, new MemoryObjectStore);
    [$company] = Companies::two();
    $user = Companies::user();
    Companies::addMember($company, $user);
    $actor = Actor::system($company->id);
    $reader = Actor::tradesman($company->id, $user->id);
    $person = People::create($company, 'Jana', '+420777123456');
    $files = app(Files::class);
    $trusted = $files->storeTrusted($actor, FileFixtures::stream(FileFixtures::png()), 'person', $person, 'communication');
    $incoming = $files->storeIncoming($actor, FileFixtures::stream(FileFixtures::png()), 'person', $person, 'communication');

    expect($trusted)->not->toBe($incoming)
        ->and(FileFixtures::contents($files->read($reader, $incoming)))->toBe(FileFixtures::png());
    $files->recordScan($actor, $incoming, ScanStatus::Clean);
    expect(FileFixtures::contents($files->read($reader, $incoming)))->toBe(FileFixtures::png())
        ->and(CompanyContext::run($company->id, fn () => DB::table('file_objects')->count()))->toBe(1);
});

it('obnoví úspěšný zápis přerušený před potvrzením právě jednou', function () {
    $store = new FailingObjectStore;
    $store->failAfterPut = true;
    app()->instance(ObjectStore::class, $store);
    [$company] = Companies::two();
    $actor = Actor::system($company->id);
    $person = People::create($company, 'Jana', '+420777123456');
    $files = app(Files::class);
    expect(fn () => $files->storeTrusted($actor, FileFixtures::stream(FileFixtures::png()), 'person', $person, 'communication'))->toThrow(RuntimeException::class);
    $object = CompanyContext::run($company->id, fn () => DB::table('file_objects')->first());
    expect($files->recover($actor, $object->id))->toBeTrue();
    expect(CompanyContext::run($company->id, fn () => DB::table('file_objects')->where('id', $object->id)->value('status')))->toBe('ready');
    expect(CompanyContext::run($company->id, fn () => DB::table('domain_events')->where('type', 'file.stored')->count()))->toBe(1);
});

it('při novém nahrání dokončí přerušený výmaz', function () {
    $store = new FailingObjectStore;
    app()->instance(ObjectStore::class, $store);
    [$company] = Companies::two();
    $actor = Actor::system($company->id);
    $person = People::create($company, 'Jana', '+420777123456');
    $files = app(Files::class);
    $upload = fn () => $files->storeTrusted($actor, FileFixtures::stream(FileFixtures::png()), 'person', $person, 'communication');
    $first = $upload();
    $store->failDelete = true;
    expect(fn () => $files->delete($actor, $first))->toThrow(RuntimeException::class);
    $store->failDelete = false;
    $second = $upload();
    expect($second)->not->toBe($first)
        ->and(CompanyContext::run($company->id, fn () => DB::table('file_objects')->count()))->toBe(1);
});

it('výsledek antiviru platí pro všechny vazby obsahu a každá dostane událost', function () {
    app()->instance(ObjectStore::class, new MemoryObjectStore);
    [$company] = Companies::two();
    $actor = Actor::system($company->id);
    $user = Companies::user();
    Companies::addMember($company, $user);
    $reader = Actor::tradesman($company->id, $user->id);
    $person = People::create($company, 'Jana', '+420777123456');
    $other = People::create($company, 'Petr', '+420777123457');
    $files = app(Files::class);
    $incoming = $files->storeIncoming($actor, FileFixtures::stream(FileFixtures::png('virus')), 'person', $person, 'communication');
    $shared = $files->storeIncoming($actor, FileFixtures::stream(FileFixtures::png('virus')), 'person', $other, 'communication');
    $trusted = $files->storeTrusted($actor, FileFixtures::stream(FileFixtures::png('virus')), 'person', $person, 'communication');
    $files->recordScan($actor, $incoming, ScanStatus::Infected);
    $files->recordScan($actor, $shared, ScanStatus::Infected);
    expect(fn () => $files->read($reader, $shared))->toThrow(ModelNotFoundException::class)
        ->and(fn () => $files->read($reader, $trusted))->toThrow(ModelNotFoundException::class)
        ->and(fn () => $files->storeTrusted($actor, FileFixtures::stream(FileFixtures::png('virus')), 'person', $other, 'communication'))->toThrow(FileRejected::class)
        // Událost dostanou všechny vazby obsahu, i systémová (#160).
        ->and(CompanyContext::run($company->id, fn () => DB::table('domain_events')->where('type', 'file.scanned')->count()))->toBe(3);
});

it('připojený soubor nelze smazat před odebráním přílohy', function () {
    app()->instance(ObjectStore::class, new MemoryObjectStore);
    [$company] = Companies::two();
    $actor = Actor::system($company->id);
    $person = People::create($company, 'Jana', '+420777123456');
    $message = Rooms::sms($company, '777123456');
    $files = app(Files::class);
    $file = $files->storeTrusted($actor, FileFixtures::stream(FileFixtures::png()), 'person', $person, 'communication');
    $attachment = $files->attach($actor, $message->messageId, $file);
    expect(fn () => $files->delete($actor, $file))->toThrow(FileRejected::class, 'Nejprve odeber přílohy zpráv.');
    $files->detach($actor, $attachment);
    expect(CompanyContext::run($company->id, fn () => DB::table('domain_events')->where('type', 'attachment.removed')->count()))->toBe(1);
    $files->delete($actor, $file);
    expect(CompanyContext::run($company->id, fn () => DB::table('files')->where('id', $file)->exists()))->toBeFalse();
});

it('příkaz obnovy odloží chybějící soubor a uvolní místo další firmě', function () {
    $store = new FailingObjectStore;
    app()->instance(ObjectStore::class, $store);
    [$first, $second] = Companies::two();
    $one = People::create($first, 'Jana', '+420777123456');
    $two = People::create($second, 'Petr', '+420777123457');
    $files = app(Files::class);
    $store->failPut = true;
    expect(fn () => $files->storeTrusted(Actor::system($first->id), FileFixtures::stream(FileFixtures::png('missing')), 'person', $one, 'communication'))->toThrow(RuntimeException::class);
    $store->failPut = false;
    $store->failAfterPut = true;
    expect(fn () => $files->storeTrusted(Actor::system($second->id), FileFixtures::stream(FileFixtures::png('present')), 'person', $two, 'communication'))->toThrow(RuntimeException::class);
    $owner = DB::connection('pgsql_owner');
    $owner->table('file_objects')->where('company_id', $first->id)->update(['updated_at' => now()->subHours(2)]);
    $owner->table('file_objects')->where('company_id', $second->id)->update(['updated_at' => now()->subHour()]);
    $rows = DB::select('select * from files_recovery_due(?, ?)', [now()->subMinute(), 5]);
    expect($rows)->toHaveCount(2)->and(array_keys((array) $rows[0]))->toBe(['company_id', 'object_id']);
    test()->artisan('files:recover', ['--minutes' => 1, '--limit' => 1])->assertExitCode(0);
    test()->artisan('files:recover', ['--minutes' => 1, '--limit' => 1])->assertExitCode(0);
    expect(CompanyContext::run($second->id, fn () => DB::table('file_objects')->value('status')))->toBe('ready')
        ->and(CompanyContext::run($first->id, fn () => DB::table('file_objects')->value('status')))->toBe('pending');
});

it('systémová kopie čekajícího obsahu zůstává skrytá až do kontroly', function () {
    app()->instance(ObjectStore::class, new MemoryObjectStore);
    [$company] = Companies::two();
    $actor = Actor::system($company->id);
    $user = Companies::user();
    Companies::addMember($company, $user);
    $reader = Actor::tradesman($company->id, $user->id);
    $person = People::create($company, 'Jana', '+420777123456');
    $files = app(Files::class);
    $incoming = $files->storeIncoming($actor, FileFixtures::stream(FileFixtures::png('wait')), 'person', $person, 'communication');
    $trusted = $files->storeTrusted($actor, FileFixtures::stream(FileFixtures::png('wait')), 'person', $person, 'communication');
    expect(fn () => $files->read($reader, $trusted))->toThrow(ModelNotFoundException::class);
    $files->recordScan($actor, $incoming, ScanStatus::Clean);
    expect(FileFixtures::contents($files->read($reader, $trusted)))->toBe(FileFixtures::png('wait'));
});

it('každá další příchozí vazba zdědí výsledek a právě jednu událost', function () {
    app()->instance(ObjectStore::class, new MemoryObjectStore);
    [$company] = Companies::two();
    $actor = Actor::system($company->id);
    $one = People::create($company, 'Jana', '+420777123456');
    $two = People::create($company, 'Petr', '+420777123457');
    $files = app(Files::class);
    $first = $files->storeIncoming($actor, FileFixtures::stream(FileFixtures::png('infected')), 'person', $one, 'communication');
    $files->recordScan($actor, $first, ScanStatus::Infected);
    $second = $files->storeIncoming($actor, FileFixtures::stream(FileFixtures::png('infected')), 'person', $two, 'communication');
    $files->recordScan($actor, $second, ScanStatus::Infected);
    $again = $files->storeIncoming($actor, FileFixtures::stream(FileFixtures::png('infected')), 'person', $two, 'communication');
    expect($again)->toBe($second);
    foreach ([$first, $second] as $id) {
        expect(CompanyContext::run($company->id, fn () => DB::table('domain_events')->where('type', 'file.scanned')->where('aggregate_id', $id)->count()))->toBe(1);
    }
});

it('systémem vytvořený obsah má rovnou čistý stav', function () {
    app()->instance(ObjectStore::class, new MemoryObjectStore);
    [$company] = Companies::two();
    $actor = Actor::system($company->id);
    $person = People::create($company, 'Jana', '+420777123456');
    app(Files::class)->storeTrusted($actor, FileFixtures::stream(FileFixtures::png('system')), 'person', $person, 'communication');
    expect(CompanyContext::run($company->id, fn () => DB::table('file_objects')->value('scan_status')))->toBe('clean');
});

it('po dni uklidí jen neohlášený objekt bez dat a příloh', function () {
    $store = new FailingObjectStore;
    $store->failPut = true;
    app()->instance(ObjectStore::class, $store);
    [$company] = Companies::two();
    $actor = Actor::system($company->id);
    $person = People::create($company, 'Jana', '+420777123456');
    $files = app(Files::class);
    expect(fn () => $files->storeIncoming($actor, FileFixtures::stream(FileFixtures::png('lost')), 'person', $person, 'communication'))->toThrow(RuntimeException::class);
    $object = CompanyContext::run($company->id, fn () => DB::table('file_objects')->first());
    DB::connection('pgsql_owner')->table('file_objects')->where('id', $object->id)->update(['created_at' => now()->subDays(2), 'updated_at' => now()->subDays(2)]);
    expect($files->recover($actor, $object->id))->toBeTrue()
        ->and(CompanyContext::run($company->id, fn () => DB::table('file_objects')->count()))->toBe(0)
        ->and(CompanyContext::run($company->id, fn () => DB::table('files')->count()))->toBe(0);
});

it('po smazání příchozí vazby lze dokončit kontrolu systémové kopie', function () {
    app()->instance(ObjectStore::class, new MemoryObjectStore);
    [$company] = Companies::two();
    $actor = Actor::system($company->id);
    $user = Companies::user();
    Companies::addMember($company, $user);
    $reader = Actor::tradesman($company->id, $user->id);
    $person = People::create($company, 'Jana', '+420777123456');
    $files = app(Files::class);
    $incoming = $files->storeIncoming($actor, FileFixtures::stream(FileFixtures::png('copied')), 'person', $person, 'communication');
    $trusted = $files->storeTrusted($actor, FileFixtures::stream(FileFixtures::png('copied')), 'person', $person, 'communication');
    $files->delete($actor, $incoming);
    expect(fn () => $files->read($reader, $trusted))->toThrow(ModelNotFoundException::class);
    $files->recordScan($actor, $trusted, ScanStatus::Clean);
    expect(FileFixtures::contents($files->read($reader, $trusted)))->toBe(FileFixtures::png('copied'))
        // Systémová kopie dostane výsledek kontroly i bez příchozí vazby (#160).
        ->and(CompanyContext::run($company->id, fn () => DB::table('domain_events')->where('type', 'file.scanned')->pluck('aggregate_id')->all()))->toBe([$trusted]);
});

it('nový pokus o nahrání a zahájení výmazu vynulují odklad obnovy', function () {
    $store = new FailingObjectStore;
    app()->instance(ObjectStore::class, $store);
    [$company] = Companies::two();
    $actor = Actor::system($company->id);
    $person = People::create($company, 'Jana', '+420777123456');
    $files = app(Files::class);
    $upload = fn () => $files->storeTrusted($actor, FileFixtures::stream(FileFixtures::png('retry')), 'person', $person, 'communication');
    $store->failPut = true;
    expect($upload)->toThrow(RuntimeException::class);
    $object = CompanyContext::run($company->id, fn () => DB::table('file_objects')->first());
    $files->deferRecovery($actor, $object->id);
    $files->deferRecovery($actor, $object->id);
    $store->failPut = false;
    $store->failAfterPut = true;
    expect($upload)->toThrow(RuntimeException::class);
    $state = CompanyContext::run($company->id, fn () => DB::table('file_objects')->first());
    expect($state->recovery_attempts)->toBe(0)->and($state->recovery_after)->toBeNull();
    expect($files->recover($actor, $object->id))->toBeTrue();
    $file = CompanyContext::run($company->id, fn () => DB::table('files')->value('id'));
    $files->deferRecovery($actor, $object->id);
    $store->failDelete = true;
    expect(fn () => $files->delete($actor, $file))->toThrow(RuntimeException::class);
    $state = CompanyContext::run($company->id, fn () => DB::table('file_objects')->first());
    expect($state->recovery_attempts)->toBe(0)->and($state->recovery_after)->toBeNull();
});

it('systém firmy přečte jen soubor jmenovaného předmětu; bez předmětu, s jiným, cizí firma, zákazník ani parťák ne (#278)', function () {
    app()->instance(ObjectStore::class, new MemoryObjectStore);
    [$first, $second] = Companies::two();
    $files = app(Files::class);
    $system = Actor::system($first->id);
    $subject = People::create($first, 'První', '+420777123456');
    $other = People::create($first, 'Druhý', '+420777654321');
    $file = $files->storeTrusted($system, FileFixtures::stream(FileFixtures::png('subject')), 'person', $subject, 'communication');
    $denied = [
        'systém bez předmětu' => fn () => $files->read($system, $file),
        'systém s jen typem předmětu' => fn () => $files->read($system, $file, 'person'),
        'systém s jiným předmětem' => fn () => $files->read($system, $file, 'person', $other),
        'systém s jiným typem předmětu' => fn () => $files->read($system, $file, 'document', $subject),
        'systém s předmětem, který není UUID' => fn () => $files->read($system, $file, 'person', 'nesmysl'),
        'systém cizí firmy' => fn () => $files->read(Actor::system($second->id), $file, 'person', $subject),
        'zákazník přes odkaz' => fn () => $files->read(Actor::customerLink($first->id, $subject), $file, 'person', $subject),
        'parťák' => fn () => $files->read(Actor::assistant($first->id), $file, 'person', $subject),
    ];

    expect(FileFixtures::contents($files->read($system, $file, 'person', strtoupper($subject))))->toBe(FileFixtures::png('subject'));
    foreach ($denied as $who => $read) {
        expect($read)->toThrow(ModelNotFoundException::class, null, $who);
    }
});
