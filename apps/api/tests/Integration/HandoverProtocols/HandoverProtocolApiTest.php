<?php

use App\Domain\Actions\Actor;
use App\Domain\Files\FileRejected;
use App\Domain\Files\Internal\Jobs\ScanFileObject;
use App\Domain\Files\Internal\Storage\ObjectStore;
use App\Domain\HandoverProtocols\Actions\DraftHandoverProtocol;
use App\Domain\HandoverProtocols\Content\HandoverContent;
use App\Domain\HandoverProtocols\HandoverProtocol;
use App\Domain\HandoverProtocols\JobHandoverProtocol;
use App\Domain\Jobs\Job;
use App\Support\Tenancy\CompanyContext;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;
use Tests\Support\Actions\RunStatement;
use Tests\Support\ApiContract;
use Tests\Support\BusinessRegister\CompanyDetailsApi;
use Tests\Support\CleanDatabase;
use Tests\Support\Companies;
use Tests\Support\CompanyActions;
use Tests\Support\Files\FileFixtures;
use Tests\Support\Files\MemoryObjectStore;
use Tests\Support\Http\IdempotencyKey;
use Tests\Support\Jobs;
use Tests\Support\People;

/*
 * Předávací protokol pro mobil (#1951): přečíst protokol a podepsat ho obrázkem podpisu z telefonu řemeslníka.
 * Chování podpisu samotného (výhrady, dokončení zakázky, kdo smí) testuje HandoverProtocolSignTest přes `Actions::run`.
 */

uses(CleanDatabase::class);

beforeEach(function () {
    $this->travelTo('2026-12-12 15:00:00');
    app()->instance(ObjectStore::class, new MemoryObjectStore);
    Queue::fake([ScanFileObject::class]);
    ['token' => $this->token, 'company' => $this->companyId, 'user' => $user] = CompanyDetailsApi::owner($this);
    $company = Companies::find($this->companyId);
    $this->job = Jobs::create($company, People::create($company, 'Jana Nováková', '+420602555111'));
    $this->protocolId = CompanyActions::string(CompanyActions::run($company, new DraftHandoverProtocol(
        $this->job, new HandoverContent('Obklad koupelny a nová baterie.', 'Spára u vany se dodělá.'),
    ), actor: Actor::tradesman($this->companyId, (string) $user->id))->data['protocol_id'] ?? null, 'Protokol nevznikl.');
    $this->showPath = '/companies/{company}/handover-protocols/{protocol}';
    $this->signPath = '/companies/{company}/handover-protocols/{protocol}/signature';

    $this->sign = fn (array $fields, string|false|null $key = null): TestResponse => $this->withToken($this->token)
        ->withHeaders(['Accept' => 'application/json', ...($key === false ? [] : IdempotencyKey::header($key))])
        ->post("/api/companies/{$this->companyId}/handover-protocols/{$this->protocolId}/signature", $fields);
    $this->png = fn (string $suffix = 'podpis'): UploadedFile => UploadedFile::fake()->createWithContent('podpis.png', FileFixtures::png($suffix));
    $this->files = fn (): array => CompanyContext::run($this->companyId, fn () => DB::table('files')->orderBy('created_at')
        ->get(['retention_class', 'subject_type', 'subject_id', 'origin'])->map(fn (object $row) => (array) $row)->all());
    $this->jobStatus = fn (): string => CompanyContext::run($this->companyId, fn () => Job::query()->findOrFail($this->job)->status->value);
});

it('přečte nepodepsaný protokol; cizí firma a neexistující protokol jsou 404', function () {
    $response = $this->withToken($this->token)->getJson("/api/companies/{$this->companyId}/handover-protocols/{$this->protocolId}");

    $response->assertOk()->assertExactJson([
        'id' => $this->protocolId, 'job_id' => $this->job, 'version' => 1, 'work' => 'Obklad koupelny a nová baterie.',
        'reservations' => 'Spára u vany se dodělá.', 'photo_file_ids' => [], 'signature_file_id' => null, 'signed_at' => null,
    ]);
    ApiContract::matches($response, 'GET', $this->showPath);
    $foreign = CompanyDetailsApi::owner($this);
    $this->withToken($foreign['token'])->getJson("/api/companies/{$foreign['company']}/handover-protocols/{$this->protocolId}")->assertNotFound();
    $this->withToken($this->token)->getJson("/api/companies/{$this->companyId}/handover-protocols/".Str::uuid7())->assertNotFound();
});

it('detail zakázky nese protokol k podpisu; po podpisu podepsaný, a jakmile vznikne další nepodepsaný, zase ten', function () {
    $detail = fn (string $job) => $this->withToken($this->token)->getJson("/api/companies/{$this->companyId}/drawer/records/jobs/{$job}")->assertOk();
    $company = Companies::find($this->companyId);
    $draft = fn (string $job): string => CompanyActions::string(CompanyActions::run($company, new DraftHandoverProtocol($job, new HandoverContent('Dveře.', null)))->data['protocol_id'] ?? null, 'Protokol nevznikl.');
    $sign = function (string $protocol): void {
        $this->protocolId = $protocol;
        ($this->sign)(['file' => ($this->png)($protocol), 'version' => 1])->assertOk();
    };
    $other = Jobs::create($company, People::create($company, 'Karel Horák', '+420602555112'));
    $first = $this->protocolId;

    $unsigned = $detail($this->job);
    ApiContract::matches($unsigned, 'GET', '/companies/{company}/drawer/records/jobs/{job}');
    expect($unsigned->json('handover_protocol'))->toBe(['id' => $first, 'signed' => false])
        ->and($detail($other)->json('handover_protocol'))->toBeNull();

    $sign($first);
    expect($detail($this->job)->json('handover_protocol'))->toBe(['id' => $first, 'signed' => true]);

    $this->travelTo('2026-12-13 15:00:00');
    $second = $draft($this->job);
    expect($detail($this->job)->json('handover_protocol'))->toBe(['id' => $second, 'signed' => false]);

    $sign($second);
    expect($detail($this->job)->json('handover_protocol'))->toBe(['id' => $second, 'signed' => true]);
});

it('protokol zakázky se čte jen ve firmě, které patří: jiná firma ho pod ID zakázky nedostane', function () {
    $foreign = CompanyDetailsApi::owner($this);

    $this->withToken($foreign['token'])->getJson("/api/companies/{$foreign['company']}/drawer/records/jobs/{$this->job}")->assertNotFound();
    expect(CompanyContext::run($foreign['company'], fn () => JobHandoverProtocol::of($this->job)))->toBeNull()
        ->and(CompanyContext::run($this->companyId, fn () => JobHandoverProtocol::of($this->job)))->toBe(['id' => $this->protocolId, 'signed' => false]);
});

it('podpis uloží obrázek jako soubor zakázky, vrátí podepsaný protokol a zakázku dokončí', function () {
    $response = ($this->sign)(['file' => ($this->png)(), 'version' => 1, 'reservations' => 'Škrábanec na dveřích sprchy.']);

    $response->assertOk();
    ApiContract::matches($response, 'POST', $this->signPath);
    $signature = $response->json('signature_file_id');
    expect($response->json())->toBe([
        'id' => $this->protocolId, 'job_id' => $this->job, 'version' => 2, 'work' => 'Obklad koupelny a nová baterie.',
        'reservations' => 'Škrábanec na dveřích sprchy.', 'photo_file_ids' => [], 'signature_file_id' => $signature,
        'signed_at' => '2026-12-12T15:00:00.000000Z',
    ])
        ->and(($this->files)())->toBe([[
            'retention_class' => 'handover_signature', 'subject_type' => 'job', 'subject_id' => $this->job, 'origin' => 'incoming',
        ]])
        ->and(($this->jobStatus)())->toBe('completed');
});

it('opakování se stejným klíčem podpis neopakuje a vrátí protokol; druhý podpis s novým klíčem odmítne bez souboru', function () {
    $key = (string) Str::uuid7();
    $first = ($this->sign)(['file' => ($this->png)(), 'version' => 1], $key)->assertOk();

    ($this->sign)(['file' => ($this->png)(), 'version' => 1], $key)->assertOk()
        ->assertJsonPath('signature_file_id', $first->json('signature_file_id'))->assertJsonPath('signed_at', $first->json('signed_at'));
    $second = ($this->sign)(['file' => ($this->png)('druhý'), 'version' => 2]);

    $second->assertStatus(422)->assertExactJson(['code' => HandoverProtocol::SIGNED, 'message' => 'Protokol už je podepsaný.']);
    ApiContract::matches($second, 'POST', $this->signPath);
    expect(($this->files)())->toHaveCount(1)
        ->and(CompanyActions::events(Companies::find($this->companyId), 'handover_protocol.signed'))->toHaveCount(1);
});

it('zastaralá verze je 409, ztracená zakázka 422; protokol zůstane nepodepsaný a soubor podpisu nevznikne', function () {
    $response = ($this->sign)(['file' => ($this->png)(), 'version' => 3]);

    $response->assertStatus(409)->assertJsonPath('code', 'conflict');
    ApiContract::matches($response, 'POST', $this->signPath);
    expect(($this->jobStatus)())->toBe('enquiry')
        ->and(($this->files)())->toBe([]);
    CompanyActions::run(Companies::find($this->companyId), new RunStatement("update jobs set status = 'lost', close_reason = 'price' where id = ?", [$this->job]));

    ($this->sign)(['file' => ($this->png)(), 'version' => 1])->assertStatus(422)->assertJsonPath('code', 'status_final');
    expect(($this->files)())->toBe([]);
});

it('jiný soubor než obrázek, chybějící soubor či verze a chybějící klíč podpis neprovedou', function (array $fields, string|false|null $key, string $code) {
    $response = ($this->sign)($fields, $key)->assertStatus(422);

    expect($response->json('code') ?? array_key_first($response->json('errors')))->toBe($code)
        ->and(($this->files)())->toBe([])
        ->and(($this->jobStatus)())->toBe('enquiry');
    ApiContract::matches($response, 'POST', $this->signPath);
})->with([
    'text místo obrázku' => [fn () => ['file' => UploadedFile::fake()->createWithContent('podpis.png', 'tohle není podpis'), 'version' => 1], null, FileRejected::INVALID_CONTENT],
    'bez souboru' => [['version' => 1], null, 'file'],
    'bez verze' => [fn () => ['file' => ($this->png)()], null, 'version'],
    'bez klíče' => [fn () => ['file' => ($this->png)(), 'version' => 1], false, 'Idempotency-Key'],
]);

it('cizí firma protokol nepodepíše (404)', function () {
    $foreign = CompanyDetailsApi::owner($this);

    $this->withToken($foreign['token'])->withHeaders(['Accept' => 'application/json', ...IdempotencyKey::header()])
        ->post("/api/companies/{$foreign['company']}/handover-protocols/{$this->protocolId}/signature", ['file' => ($this->png)(), 'version' => 1])
        ->assertNotFound();
    expect(($this->jobStatus)())->toBe('enquiry');
});
