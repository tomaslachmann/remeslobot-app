<?php

use App\Domain\Actions\Actor;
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
use Symfony\Component\HttpFoundation\Response;
use Tests\Support\ApiContract;
use Tests\Support\BusinessRegister\CompanyDetailsApi;
use Tests\Support\CleanDatabase;
use Tests\Support\Companies;
use Tests\Support\Conversations;
use Tests\Support\Files\FileFixtures;
use Tests\Support\Files\MemoryObjectStore;

/*
 * Soubor od řemeslníka do rozhovoru s parťákem (#504 B0) přes API pro mobil: uložení do souborů firmy,
 * záznam `file_user`, idempotence podle ID záznamu, izolace a stav „ještě se kontroluje“ místo 404.
 * Kontrolu virů (#160) tu nikdo nespustí, soubor zůstane čekat, dokud ji test nezapíše.
 */

uses(CleanDatabase::class);

const FILE_PATH = '/companies/{company}/conversation/files/{entry}';

beforeEach(function () {
    $this->travelTo('2026-11-23 09:00:00');
    app()->instance(ObjectStore::class, new MemoryObjectStore);
    Queue::fake([ScanFileObject::class]);
    ['token' => $this->token, 'company' => $this->company, 'user' => $user] = CompanyDetailsApi::owner($this);
    $this->userId = $user->id;
});

/** @return TestResponse<Response> */
function sendFile(mixed $test, string $token, string $company, string $entry, ?string $bytes, ?string $text = null): TestResponse
{
    $data = [...($bytes === null ? [] : ['file' => UploadedFile::fake()->createWithContent('uctenka.png', $bytes)]), ...($text === null ? [] : ['text' => $text])];

    return $test->withToken($token)->withHeader('Accept', 'application/json')->put("/api/companies/{$company}/conversation/files/{$entry}", $data);
}

/** @return list<array{retention_class: string, subject_type: string, subject_id: string, origin: string, scan_status: string}> */
function conversationFiles(string $company): array
{
    return CompanyContext::run($company, fn () => DB::table('files')->join('file_objects', 'files.object_id', '=', 'file_objects.id')
        ->orderBy('files.created_at')->get(['retention_class', 'subject_type', 'subject_id', 'origin', 'scan_status'])
        ->map(fn (object $row) => (array) $row)->all());
}

function fileOfEntry(string $company, string $userId, string $entry): string
{
    $body = UserContext::run($userId, fn () => CompanyContext::run($company, fn () => ConversationEntry::query()->findOrFail($entry)->body));

    return is_string($body['file_id'] ?? null) ? $body['file_id'] : throw new LogicException('Záznam nemá soubor.');
}

it('řemeslník pošle fotku s větou: soubor firmy čeká na kontrolu a v rozhovoru je záznam s větou', function () {
    $entry = (string) Str::uuid7();

    $sent = sendFile($this, $this->token, $this->company, $entry, FileFixtures::png('uctenka'), 'Posílám účtenku z Hornbachu.');

    $sent->assertOk()->assertExactJson([
        'id' => $entry, 'kind' => 'file_user', 'author' => 'tradesman', 'seq' => 1, 'date' => '2026-11-23',
        'created_at' => $sent->json('created_at'), 'text' => 'Posílám účtenku z Hornbachu.', 'block' => null,
        'proposal_id' => null, 'step_id' => null, 'turn_id' => null, 'thinking' => null,
    ]);
    ApiContract::matches($sent, 'PUT', FILE_PATH);
    expect(conversationFiles($this->company))->toBe([[
        'retention_class' => 'conversation_file', 'subject_type' => 'company', 'subject_id' => $this->company, 'origin' => 'incoming', 'scan_status' => 'pending',
    ]])->and(Conversations::events($this->company))->toEqual([['type' => 'conversation_entry.added', 'payload' => [
        'kind' => 'file_user', 'user_id' => $this->userId, 'seq' => 1, 'proposal_id' => null, 'step_id' => null, 'turn_id' => null,
    ]]])->and(Conversations::events($this->company))->toContainNoPersonalData(['Hornbachu']);
});

it('fotka bez věty má prázdný text a model dostane ID souboru jako data', function () {
    $entry = (string) Str::uuid7();

    sendFile($this, $this->token, $this->company, $entry, FileFixtures::png())->assertOk()->assertJsonPath('text', null);
    $file = fileOfEntry($this->company, $this->userId, $entry);
    $stored = UserContext::run($this->userId, fn () => CompanyContext::run($this->company, fn () => ConversationEntry::query()->findOrFail($entry)));

    expect(CompanyContext::run($this->company, fn () => app(EntryDigest::class)->facts([$stored])))->toBe([$entry => ['file_id' => $file]]);
});

it('opakovaný požadavek se stejným souborem vrátí tentýž záznam; jiný soubor se stejným ID je odmítnutí', function () {
    $entry = (string) Str::uuid7();
    $first = sendFile($this, $this->token, $this->company, $entry, FileFixtures::png('a'), 'Účtenka.')->assertOk();

    sendFile($this, $this->token, $this->company, $entry, FileFixtures::png('a'), 'Účtenka.')->assertOk()
        ->assertJsonPath('seq', $first->json('seq'))->assertJsonPath('created_at', $first->json('created_at'));
    $taken = sendFile($this, $this->token, $this->company, $entry, FileFixtures::png('b'), 'Účtenka.');

    $taken->assertStatus(422)->assertExactJson(['code' => 'entry_id_taken', 'message' => 'Záznam s tímto ID už existuje.']);
    ApiContract::matches($taken, 'PUT', FILE_PATH);
    expect(Conversations::visible(Companies::find($this->company), $this->userId))->toBe(1)
        ->and(Conversations::events($this->company))->toHaveCount(1);
});

it('nepovolený obsah, chybějící soubor a příliš dlouhá věta záznam nepřipíšou', function (?string $bytes, ?string $text, string $code) {
    $response = sendFile($this, $this->token, $this->company, (string) Str::uuid7(), $bytes, $text)->assertStatus(422);

    expect($response->json('code') ?? array_key_first($response->json('errors')))->toBe($code)
        ->and(Conversations::visible(Companies::find($this->company), $this->userId))->toBe(0);
    ApiContract::matches($response, 'PUT', FILE_PATH);
})->with([
    'text místo obrázku' => ['tohle není fotka', null, FileRejected::INVALID_CONTENT],
    'bez souboru' => [null, 'Účtenka.', 'file'],
    'věta delší než zpráva' => [FileFixtures::png(), str_repeat('a', 10001), 'text'],
]);

it('člen firmy pošle fotku do svého rozhovoru; vlastník ji v rozhovoru nevidí a cizí firma dá 404', function () {
    ['token' => $memberToken, 'user' => $member] = CompanyDetailsApi::owner($this);
    Companies::addMember(Companies::find($this->company), $member, 'member');
    ['company' => $foreign] = CompanyDetailsApi::owner($this);

    sendFile($this, $memberToken, $this->company, (string) Str::uuid7(), FileFixtures::png('clen'))->assertOk()->assertJsonPath('author', 'tradesman');
    sendFile($this, $this->token, $foreign, (string) Str::uuid7(), FileFixtures::png('cizi'))->assertNotFound();

    expect(Conversations::visible(Companies::find($this->company), $member->id))->toBe(1)
        ->and(Conversations::visible(Companies::find($this->company), $this->userId))->toBe(0)
        ->and(conversationFiles($foreign))->toBe([]);
});

it('soubor v kontrole virů čte jako 404, ale firma pozná, že se ještě kontroluje; cizí firma ne', function () {
    $entry = (string) Str::uuid7();
    sendFile($this, $this->token, $this->company, $entry, FileFixtures::png('sken'))->assertOk();
    $file = fileOfEntry($this->company, $this->userId, $entry);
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
    sendFile($this, $this->token, $this->company, $entry, FileFixtures::png('virus'))->assertOk();
    $file = fileOfEntry($this->company, $this->userId, $entry);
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
