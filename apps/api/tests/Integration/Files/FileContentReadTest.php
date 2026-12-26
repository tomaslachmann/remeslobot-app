<?php

use App\Domain\Actions\Actor;
use App\Domain\Files\Files;
use App\Domain\Files\Internal\Jobs\ScanFileObject;
use App\Domain\Files\Internal\Storage\ObjectStore;
use App\Domain\Files\ScanStatus;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;
use Tests\Support\BusinessRegister\CompanyDetailsApi;
use Tests\Support\CleanDatabase;
use Tests\Support\Files\FileFixtures;
use Tests\Support\Files\MemoryObjectStore;

/*
 * Stažení souboru firmy (#1548): jeden endpoint pro všechny soubory, stejné 404 pro cizí, smazaný,
 * nezkontrolovaný i neexistující.
 */

uses(CleanDatabase::class);

beforeEach(function () {
    app()->instance(ObjectStore::class, new MemoryObjectStore);
    FileFixtures::bindRetention();
    Queue::fake([ScanFileObject::class]);
    ['token' => $this->token, 'company' => $this->company] = CompanyDetailsApi::owner($this);
    $this->bytes = FileFixtures::png('uctenka');
    $this->store = function (string $company, ?ScanStatus $scan = ScanStatus::Clean): string {
        $system = Actor::system($company);
        $file = app(Files::class)->storeIncoming($system, FileFixtures::stream($this->bytes), 'company', $company, 'communication');
        if ($scan !== null) {
            app(Files::class)->recordScan($system, $file, $scan);
        }

        return $file;
    };
    $this->get = fn (string $file, ?string $token = null, ?string $company = null): TestResponse => $this->withToken($token ?? $this->token)
        ->withHeader('Accept', 'application/json')->get('/api/companies/'.($company ?? $this->company)."/files/{$file}");
});

it('čistý soubor vlastní firmy: uložené bajty a jeho typ', function () {
    $file = ($this->store)($this->company);

    $response = ($this->get)($file);

    $response->assertOk()->assertHeader('Content-Type', 'image/png')->assertHeader('X-Content-Type-Options', 'nosniff')
        ->assertHeader('Content-Disposition', 'inline; filename=fotka.png')->assertHeader('Content-Length', (string) strlen($this->bytes));
    expect($response->streamedContent())->toBe($this->bytes);
});

it('smazaný soubor je 404', function () {
    $file = ($this->store)($this->company);
    app(Files::class)->delete(Actor::system($this->company), $file);

    ($this->get)($file)->assertNotFound();
});

it('nezkontrolovaný a závadný soubor je 404', function (?ScanStatus $scan) {
    ($this->get)(($this->store)($this->company, $scan))->assertNotFound();
})->with([null, ScanStatus::Unverifiable]);

it('cizí firma se k souboru nedostane ani přes svou adresu; neznámé id je 404', function () {
    $file = ($this->store)($this->company);
    $other = CompanyDetailsApi::owner($this);

    ($this->get)($file, $other['token'], $other['company'])->assertNotFound();
    ($this->get)($file, $other['token'])->assertNotFound();
    ($this->get)((string) Str::uuid7())->assertNotFound();
});

it('bez přihlášení 401', function () {
    $file = ($this->store)($this->company);

    // Hlavičky a přihlášený uživatel z přípravy testu (registrace vlastníka) se do tohohle čtení nesmí přenést.
    $this->flushHeaders();
    app('auth')->forgetGuards();

    $this->withHeader('Accept', 'application/json')->get("/api/companies/{$this->company}/files/{$file}")->assertUnauthorized();
});
