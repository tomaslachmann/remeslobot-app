<?php

use App\Domain\Actions\Actor;
use App\Domain\Ai\FakeModel;
use App\Domain\Ai\Reply;
use App\Domain\Assistant\AssistantMode;
use App\Domain\Assistant\AssistantTurns;
use App\Domain\Assistant\RunAssistantTurn;
use App\Domain\Assistant\Subjects\Conversation\ConversationTurnSubject;
use App\Domain\Assistant\Subjects\Conversation\EntryDigest;
use App\Domain\Conversation\ConversationEntry;
use App\Domain\Files\FileRejected;
use App\Domain\Files\Files;
use App\Domain\Files\Internal\Jobs\ScanFileObject;
use App\Domain\Files\Internal\Storage\ObjectStore;
use App\Domain\Files\ScanStatus;
use App\Domain\Files\StoredFiles;
use App\Support\Tenancy\CompanyContext;
use App\Support\Tenancy\UserContext;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;
use Tests\Support\ApiContract;
use Tests\Support\Assistant\TradesmanTurns;
use Tests\Support\Assistant\Turns;
use Tests\Support\BusinessRegister\CompanyDetailsApi;
use Tests\Support\CleanDatabase;
use Tests\Support\Companies;
use Tests\Support\Conversations;
use Tests\Support\Files\FailingObjectStore;
use Tests\Support\Files\FileFixtures;
use Tests\Support\Files\MemoryObjectStore;
use Tests\Support\Files\OfficeFixtures;

/*
 * Soubor od řemeslníka do rozhovoru s parťákem (#504 B0) přes API pro mobil: uložení do souborů firmy,
 * záznam `file_user`, jen obrázky, limity velikosti, idempotence podle ID záznamu, izolace, vstup tahu
 * a stav „ještě se kontroluje“.
 * Kontrolu virů (#160) tu nikdo nespustí, soubor zůstane čekat, dokud ji test nezapíše.
 */

uses(CleanDatabase::class);

beforeEach(function () {
    $this->travelTo('2026-11-23 09:00:00');
    app()->instance(ObjectStore::class, new MemoryObjectStore);
    Queue::fake([ScanFileObject::class]);
    ['token' => $this->token, 'company' => $this->company, 'user' => $user] = CompanyDetailsApi::owner($this);
    $this->userId = $user->id;
    $this->filePath = '/companies/{company}/conversation/files/{entry}';

    $this->sendFile = fn (string $token, string $company, string $entry, ?string $bytes, ?string $text = null): TestResponse => $this
        ->withToken($token)->withHeader('Accept', 'application/json')->put("/api/companies/{$company}/conversation/files/{$entry}", [
            ...($bytes === null ? [] : ['file' => UploadedFile::fake()->createWithContent('uctenka.png', $bytes)]),
            ...($text === null ? [] : ['text' => $text]),
        ]);

    $this->conversationFiles = fn (string $company): array => CompanyContext::run($company, fn () => DB::table('files')
        ->join('file_objects', 'files.object_id', '=', 'file_objects.id')->orderBy('files.created_at')
        ->get(['retention_class', 'subject_type', 'subject_id', 'origin', 'scan_status'])->map(fn (object $row) => (array) $row)->all());

    $this->fileOfEntry = function (string $company, string $userId, string $entry): string {
        $body = UserContext::run($userId, fn () => CompanyContext::run($company, fn () => ConversationEntry::query()->findOrFail($entry)->body));

        return is_string($body['file_id'] ?? null) ? $body['file_id'] : throw new LogicException('Záznam nemá soubor.');
    };
});

it('řemeslník pošle fotku s větou: soubor firmy čeká na kontrolu a v rozhovoru je záznam s větou', function () {
    $entry = (string) Str::uuid7();

    $sent = ($this->sendFile)($this->token, $this->company, $entry, FileFixtures::png('uctenka'), 'Posílám účtenku z Hornbachu.');

    $sent->assertOk()->assertExactJson([
        'id' => $entry, 'kind' => 'file_user', 'author' => 'tradesman', 'seq' => 1, 'date' => '2026-11-23',
        'created_at' => $sent->json('created_at'), 'text' => 'Posílám účtenku z Hornbachu.', 'block' => null,
        'proposal_id' => null, 'step_id' => null, 'turn_id' => null, 'thinking' => null,
    ]);
    ApiContract::matches($sent, 'PUT', $this->filePath);
    expect(($this->conversationFiles)($this->company))->toBe([[
        'retention_class' => 'conversation_file', 'subject_type' => 'company', 'subject_id' => $this->company, 'origin' => 'incoming', 'scan_status' => 'pending',
    ]])->and(Conversations::events($this->company))->toEqual([['type' => 'conversation_entry.added', 'payload' => [
        'kind' => 'file_user', 'user_id' => $this->userId, 'seq' => 1, 'proposal_id' => null, 'step_id' => null, 'turn_id' => null,
    ]]])->and(Conversations::events($this->company))->toContainNoPersonalData(['Hornbachu']);
});

it('fotka bez věty má prázdný text a model dostane ID souboru jako data', function () {
    $entry = (string) Str::uuid7();

    ($this->sendFile)($this->token, $this->company, $entry, FileFixtures::png())->assertOk()->assertJsonPath('text', null);
    $file = ($this->fileOfEntry)($this->company, $this->userId, $entry);
    $stored = UserContext::run($this->userId, fn () => CompanyContext::run($this->company, fn () => ConversationEntry::query()->findOrFail($entry)));

    expect(CompanyContext::run($this->company, fn () => app(EntryDigest::class)->facts([$stored])))->toBe([$entry => ['file_id' => $file]]);
});

it('opakovaný požadavek se stejným souborem vrátí tentýž záznam; jiný soubor se stejným ID je odmítnutí', function () {
    $entry = (string) Str::uuid7();
    $first = ($this->sendFile)($this->token, $this->company, $entry, FileFixtures::png('a'), 'Účtenka.')->assertOk();

    ($this->sendFile)($this->token, $this->company, $entry, FileFixtures::png('a'), 'Účtenka.')->assertOk()
        ->assertJsonPath('seq', $first->json('seq'))->assertJsonPath('created_at', $first->json('created_at'));
    $taken = ($this->sendFile)($this->token, $this->company, $entry, FileFixtures::png('b'), 'Účtenka.');

    $taken->assertStatus(422)->assertExactJson(['code' => 'entry_id_taken', 'message' => 'Záznam s tímto ID už existuje.']);
    ApiContract::matches($taken, 'PUT', $this->filePath);
    // Soubor se ukládá dřív než záznam: jiná fotka pod obsazeným ID zůstane bez záznamu (TODO(#296) v retenci).
    expect(Conversations::visible(Companies::find($this->company), $this->userId))->toBe(1)
        ->and(Conversations::events($this->company))->toHaveCount(1)
        ->and(($this->conversationFiles)($this->company))->toHaveCount(2);
});

it('nepovolený obsah, chybějící soubor a příliš dlouhá věta záznam nepřipíšou', function (?string $bytes, ?string $text, string $code) {
    $response = ($this->sendFile)($this->token, $this->company, (string) Str::uuid7(), $bytes, $text)->assertStatus(422);

    expect($response->json('code') ?? array_key_first($response->json('errors')))->toBe($code)
        ->and(Conversations::visible(Companies::find($this->company), $this->userId))->toBe(0)
        ->and(($this->conversationFiles)($this->company))->toBe([]);
    ApiContract::matches($response, 'PUT', $this->filePath);
})->with([
    'text místo obrázku' => ['tohle není fotka', null, FileRejected::INVALID_CONTENT],
    'povolený soubor, ale ne obrázek (ISDOC)' => ['<?xml version="1.0"?><Invoice xmlns="http://isdoc.cz/namespace/2013" version="6.0.2"/>', null, FileRejected::TYPE_NOT_ACCEPTED],
    'Word do rozhovoru nejde' => [fn () => OfficeFixtures::docx(), null, FileRejected::TYPE_NOT_ACCEPTED],
    'bez souboru' => [null, 'Účtenka.', 'file'],
    'věta delší než zpráva' => [FileFixtures::png(), str_repeat('a', 10001), 'text'],
]);

it('člen firmy pošle fotku do svého rozhovoru; vlastník ji v rozhovoru nevidí a cizí firma dá 404', function () {
    ['token' => $memberToken, 'user' => $member] = CompanyDetailsApi::owner($this);
    Companies::addMember(Companies::find($this->company), $member, 'member');
    ['company' => $foreign] = CompanyDetailsApi::owner($this);

    ($this->sendFile)($memberToken, $this->company, (string) Str::uuid7(), FileFixtures::png('clen'))->assertOk()->assertJsonPath('author', 'tradesman');
    ($this->sendFile)($this->token, $foreign, (string) Str::uuid7(), FileFixtures::png('cizi'))->assertNotFound();

    expect(Conversations::visible(Companies::find($this->company), $member->id))->toBe(1)
        ->and(Conversations::visible(Companies::find($this->company), $this->userId))->toBe(0)
        ->and(($this->conversationFiles)($foreign))->toBe([]);
});

it('soubor, který PHP kvůli velikosti zahodilo, je file_too_large, ne chyba validace', function (int $error) {
    $path = tempnam(sys_get_temp_dir(), 'upload-');
    $upload = new UploadedFile((string) $path, 'velka.jpg', 'image/jpeg', $error, true);

    $response = $this->withToken($this->token)->withHeader('Accept', 'application/json')
        ->put("/api/companies/{$this->company}/conversation/files/".Str::uuid7(), ['file' => $upload]);

    $response->assertStatus(413)->assertExactJson(['code' => FileRejected::TOO_LARGE, 'message' => 'Soubor překračuje povolenou velikost.']);
    ApiContract::matches($response, 'PUT', $this->filePath);
    expect(Conversations::visible(Companies::find($this->company), $this->userId))->toBe(0);
})->with(['nad upload_max_filesize' => UPLOAD_ERR_INI_SIZE, 'nad limit formuláře' => UPLOAD_ERR_FORM_SIZE]);

it('požadavek nad limit těla odmítne server 413 podle kontraktu', function () {
    $response = $this->withToken($this->token)->call('PUT', "/api/companies/{$this->company}/conversation/files/".Str::uuid7(), server: [
        'CONTENT_LENGTH' => (string) (27 * 1024 * 1024), 'HTTP_ACCEPT' => 'application/json',
    ]);

    $response->assertStatus(413);
    ApiContract::matches($response, 'PUT', $this->filePath);
});

it('během noční údržby kontroly virů je file_maintenance a nic se neuloží', function () {
    config(['files.maintenance.enabled' => true, 'files.maintenance.start' => '09:00', 'files.maintenance.minutes' => 30, 'files.maintenance.timezone' => 'UTC']);

    $response = ($this->sendFile)($this->token, $this->company, (string) Str::uuid7(), FileFixtures::png('udrzba'));

    $response->assertStatus(422)->assertJsonPath('code', FileRejected::MAINTENANCE);
    ApiContract::matches($response, 'PUT', $this->filePath);
    expect(($this->conversationFiles)($this->company))->toBe([])
        ->and(Conversations::visible(Companies::find($this->company), $this->userId))->toBe(0);
});

it('fotka spustí tah a jeho vstup nese soubor, i když je bez věty', function () {
    TradesmanTurns::install();
    Queue::fake([ScanFileObject::class, RunAssistantTurn::class]);
    $model = FakeModel::swap([Reply::withText('Fotku mám.')]);
    // Konzumenti začínají „od teď“: první běh založí kurzory, až pak přijde fotka.
    Turns::drainEvents();
    $entry = (string) Str::uuid7();
    ($this->sendFile)($this->token, $this->company, $entry, FileFixtures::png('tah'))->assertOk();
    Turns::drainEvents();
    Queue::assertPushed(RunAssistantTurn::class);

    app(AssistantTurns::class)->run($this->company, ConversationTurnSubject::NAME, $this->userId, AssistantMode::Tradesman);
    $input = json_decode(Turns::inputsOf($model->prompts()[0]), true)[0];

    expect($input['id'])->toBe($entry)
        ->and($input['body'])->toBe('')
        ->and($input['file_id'])->toBe(($this->fileOfEntry)($this->company, $this->userId, $entry));
});

it('nedokončené nahrání se jako „ještě se kontroluje“ nehlásí', function () {
    $store = new FailingObjectStore;
    $store->failPut = true;
    app()->instance(ObjectStore::class, $store);
    $owner = Actor::tradesman($this->company, $this->userId);

    expect(fn () => app(Files::class)->storeIncoming($owner, FileFixtures::stream(FileFixtures::png('nedokoncena')), 'company', $this->company, 'conversation_file', 'image'))
        ->toThrow(RuntimeException::class, 'Porucha zápisu.');
    $file = CompanyContext::run($this->company, fn () => DB::table('files')->value('id'));
    $unfinished = CompanyContext::run($this->company, fn () => DB::table('files')->join('file_objects', 'files.object_id', '=', 'file_objects.id')->first(['announced', 'status', 'scan_status']));

    expect($unfinished)->toEqual((object) ['announced' => false, 'status' => 'pending', 'scan_status' => 'pending'])
        ->and(CompanyContext::run($this->company, fn () => StoredFiles::awaitsScan((string) $file)))->toBeFalse();
});

it('soubor v kontrole virů čte jako 404, ale firma pozná, že se ještě kontroluje; cizí firma ne', function () {
    $entry = (string) Str::uuid7();
    ($this->sendFile)($this->token, $this->company, $entry, FileFixtures::png('sken'))->assertOk();
    $file = ($this->fileOfEntry)($this->company, $this->userId, $entry);
    $owner = Actor::tradesman($this->company, $this->userId);
    ['company' => $foreign] = CompanyDetailsApi::owner($this);
    $files = app(Files::class);

    expect(fn () => $files->image($owner, $file))->toThrow(ModelNotFoundException::class)
        ->and(CompanyContext::run($this->company, fn () => StoredFiles::awaitsScan($file)))->toBeTrue()
        ->and(CompanyContext::run($foreign, fn () => StoredFiles::awaitsScan($file)))->toBeFalse();

    $files->recordScan(Actor::system($this->company), $file, ScanStatus::Clean);
    expect($files->image($owner, $file)?->mediaType)->toBe('image/png')
        ->and(CompanyContext::run($this->company, fn () => StoredFiles::awaitsScan($file)))->toBeFalse();
});

it('zavirovaný soubor z rozhovoru se nečte a nečeká, takže ho nikdo nebude slibovat „za chvíli“', function () {
    $entry = (string) Str::uuid7();
    ($this->sendFile)($this->token, $this->company, $entry, FileFixtures::png('virus'))->assertOk();
    $file = ($this->fileOfEntry)($this->company, $this->userId, $entry);
    app(Files::class)->recordScan(Actor::system($this->company), $file, ScanStatus::Infected, 'Eicar-Test-Signature');

    expect(fn () => app(Files::class)->image(Actor::tradesman($this->company, $this->userId), $file))->toThrow(ModelNotFoundException::class)
        ->and(CompanyContext::run($this->company, fn () => StoredFiles::awaitsScan($file)))->toBeFalse();
});

it('soubor z rozhovoru ani účtenku retence nesmaže, dokud o lhůtě nerozhodne #296 a #487', function (string $retention) {
    $company = Companies::find($this->company);
    $file = app(Files::class)->storeTrusted(Actor::system($company->id), FileFixtures::stream(FileFixtures::png($retention)), 'company', $company->id, $retention);

    expect(fn () => app(Files::class)->delete(Actor::system($company->id), $file))
        ->toThrow(fn (FileRejected $e) => expect($e->reasonCode)->toBe(FileRejected::RETENTION_UNDECIDED));
})->with(['conversation_file', 'receipt']);

it('záznam souboru bere jen soubor firmy, bez polí navíc a s neprázdnou větou', function (Closure $body, string $code) {
    $company = Companies::find($this->company);
    $own = app(Files::class)->storeTrusted(Actor::system($company->id), FileFixtures::stream(FileFixtures::png('vlastni')), 'company', $company->id, 'conversation_file');
    ['company' => $foreignId] = CompanyDetailsApi::owner($this);
    $foreign = app(Files::class)->storeTrusted(Actor::system($foreignId), FileFixtures::stream(FileFixtures::png('cizi')), 'company', $foreignId, 'conversation_file');

    $result = Conversations::append(Actor::tradesman($company->id, $this->userId), $this->userId, 'file_user', $body($own, $foreign));

    expect($result->ok())->toBeFalse()->and($result->rejectionCode('none'))->toBe($code)
        ->and(Conversations::visible($company, $this->userId))->toBe(0);
})->with([
    'soubor cizí firmy' => [fn (string $own, string $foreign) => ['file_id' => $foreign], 'unknown_file'],
    'pole navíc' => [fn (string $own) => ['file_id' => $own, 'room_id' => $own], 'invalid_entry'],
    'prázdná věta' => [fn (string $own) => ['file_id' => $own, 'text' => '  '], 'invalid_entry'],
    'bez souboru' => [fn () => ['text' => 'Účtenka.'], 'invalid_entry'],
]);
