<?php

use App\Domain\Actions\Action;
use App\Domain\Actions\ActionContext;
use App\Domain\Actions\Actions;
use App\Domain\Actions\Actor;
use App\Domain\Files\Files;
use App\Domain\Files\Internal\Storage\ObjectStore;
use App\Support\Tenancy\CompanyContext;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Tests\Support\CistaDatabaze;
use Tests\Support\Files\FailingObjectStore;
use Tests\Support\Files\MemoryObjectStore;
use Tests\Support\Firmy;
use Tests\Support\People;
use Tests\Support\Rooms;

uses(CistaDatabaze::class);

it('ukládá jednou, čte jen vlastní firmě a při poslední vazbě smaže objekt', function (string $adapter) {
    if ($adapter === 'memory') {
        app()->instance(ObjectStore::class, new MemoryObjectStore);
    }
    [$first, $second] = Firmy::dve();
    $files = app(Files::class);
    $actor = Actor::system($first->id);
    $subject = People::create($first, 'První', '+420777123456');
    $one = $files->storeTrusted($actor, 'photo data', 'person', $subject, 'communication');
    $again = $files->storeTrusted($actor, 'photo data', 'person', $subject, 'communication');
    $anotherPerson = People::create($first, 'Druhý', '+420777654321');
    $another = $files->storeTrusted($actor, 'photo data', 'person', $anotherPerson, 'communication');
    $stored = CompanyContext::run($first->id, fn () => DB::table('file_objects')->first());

    expect($again)->toBe($one)->and($another)->not->toBe($one)
        ->and(CompanyContext::run($first->id, fn () => $files->read($one)))->toBe('photo data')
        ->and($stored->sha256)->toBe(hash('sha256', 'photo data'))
        ->and($stored->mime)->toBe('text/plain')
        ->and($stored->storage_key)->toStartWith($first->id.'/')
        ->and(fn () => CompanyContext::run($second->id, fn () => $files->read($one)))->toThrow(RuntimeException::class, 'není dostupný');
    expect(fn () => $files->delete(Actor::assistant($first->id), $one))->toThrow(LogicException::class, 'jen systémový proces');
    $files->delete($actor, $one);
    expect(CompanyContext::run($first->id, fn () => $files->read($another)))->toBe('photo data');
    $files->delete($actor, $another);
    expect(CompanyContext::run($first->id, fn () => DB::table('file_objects')->count()))->toBe(0)
        ->and(fn () => app(ObjectStore::class)->get($stored->storage_key))->toThrow(Exception::class);
})->with(['memory', 'disk']);

it('příchozí obsah je po kontrole virů dostupný a zpráva smí mít jen přílohu téže firmy', function () {
    app()->instance(ObjectStore::class, new MemoryObjectStore);
    [$first, $second] = Firmy::dve();
    $files = app(Files::class);
    $message = Rooms::sms($first, '777123456');
    $subject = People::create($first, 'První', '+420777654321');
    $otherSubject = People::create($second, 'Druhý', '+420777111222');
    $file = $files->storeIncoming(Actor::system($first->id), 'inbound content', 'person', $subject, 'communication');
    $foreign = $files->storeTrusted(Actor::system($second->id), 'foreign content', 'person', $otherSubject, 'communication');

    // Čistý příchozí soubor je po kontrole hned dostupný (#160); karanténa nečeká na schválení.
    expect(CompanyContext::run($first->id, fn () => $files->read($file)))->toBe('inbound content')
        ->and(fn () => $files->storeTrusted(Actor::system($first->id), 'wrong owner', 'person', $otherSubject, 'communication'))->toThrow(RuntimeException::class, 'v této firmě neexistuje');
    $attachment = $files->attach(Actor::system($first->id), $message->messageId, $file);
    expect($files->attach(Actor::system($first->id), $message->messageId, $file))->toBe($attachment)
        ->and(fn () => $files->attach(Actor::system($first->id), $message->messageId, $foreign))->toThrow(QueryException::class);
});

it('po selhání zápisu nebo výmazu lze operaci bezpečně zopakovat', function () {
    $store = new FailingObjectStore;
    app()->instance(ObjectStore::class, $store);
    [$company] = Firmy::dve();
    $files = app(Files::class);
    $actor = Actor::system($company->id);
    $subject = People::create($company, 'První', '+420777111222');
    $upload = fn () => $files->storeTrusted($actor, 'recovery data', 'person', $subject, 'communication');
    $store->failPut = true;
    expect($upload)->toThrow(RuntimeException::class, 'Porucha zápisu');
    $pending = CompanyContext::run($company->id, fn () => DB::table('file_objects')->first());
    expect($pending->status)->toBe('pending');
    $store->failPut = false;
    $file = $upload();
    expect(CompanyContext::run($company->id, fn () => $files->read($file)))->toBe('recovery data');

    $store->failDelete = true;
    expect(fn () => $files->delete($actor, $file))->toThrow(RuntimeException::class, 'Porucha výmazu');
    $deleting = CompanyContext::run($company->id, fn () => DB::table('file_objects')->first());
    expect($deleting->status)->toBe('deleting')->and(fn () => CompanyContext::run($company->id, fn () => $files->read($file)))->toThrow(RuntimeException::class);
    $store->failDelete = false;
    $files->delete($actor, $file);
    expect(CompanyContext::run($company->id, fn () => DB::table('file_objects')->count()))->toBe(0);
});

it('retenční třídu záznamu nelze po vytvoření přepsat', function () {
    app()->instance(ObjectStore::class, new MemoryObjectStore);
    [$company] = Firmy::dve();
    $files = app(Files::class);
    $person = People::create($company, 'Jana', '+420777123456');
    $file = $files->storeTrusted(Actor::system($company->id), 'retained', 'person', $person, 'communication');
    $change = new class($file) implements Action
    {
        public function __construct(public string $fileId) {}

        public function handle(ActionContext $context): array
        {
            DB::table('files')->where('id', $this->fileId)->update(['retention_class' => 'other']);

            return [];
        }
    };
    expect(fn () => app(Actions::class)->run(Actor::system($company->id), $change))
        ->toThrow(QueryException::class, 'Retenční třídu souboru nelze měnit');
});
