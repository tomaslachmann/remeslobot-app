<?php

use App\Domain\Actions\Action;
use App\Domain\Actions\Actor;
use App\Domain\Actions\Outcome;
use App\Domain\Actions\Result;
use App\Domain\Files\Files;
use App\Domain\Files\Internal\Jobs\ScanFileObject;
use App\Domain\Files\Internal\Storage\ObjectStore;
use App\Domain\HandoverProtocols\Actions\DraftHandoverProtocol;
use App\Domain\HandoverProtocols\Actions\EditHandoverProtocol;
use App\Domain\HandoverProtocols\Actions\SignHandoverProtocol;
use App\Domain\HandoverProtocols\Content\HandoverContent;
use App\Domain\HandoverProtocols\HandoverProtocol;
use App\Domain\HandoverProtocols\Signing\HandoverSignatureRetention;
use App\Domain\Jobs\Job;
use App\Support\Tenancy\CompanyContext;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Str;
use Tests\Support\Actions\RunStatement;
use Tests\Support\CleanDatabase;
use Tests\Support\Companies;
use Tests\Support\CompanyActions;
use Tests\Support\Files\FileFixtures;
use Tests\Support\Files\MemoryObjectStore;
use Tests\Support\Jobs;
use Tests\Support\People;

/*
 * Předávací protokol, díl 2 (#1951): podpis zákazníka a dokončení zakázky přes šev 1 (`Actions::run`).
 *
 * | Situace | Výsledek |
 * |---|---|
 * | zákazník podepíše | podpis uložen, protokol neměnný, zakázka dokončená |
 * | zákazník má výhradu | výhrada v protokolu, podpis platí |
 * | zákazník odmítne podepsat | protokol zůstane nepodepsaný, zakázka nedokončená |
 * | zakázka je už dokončená | protokol ji jen doloží, stav se nemění |
 * | druhý podpis téhož protokolu | odmítnuto, nic se nezmění |
 * | Bára, zákazník přes odkaz, systém | odmítnuto, nic se nezmění |
 * | soubor podpisu chybí, není obrázkem podpisu, patří jiné zakázce nebo jen firmě | odmítnuto |
 * | zakázka mezitím ztracená, stará verze, cizí firma | odmítnuto / konflikt / 404 |
 * | soubor podpisu bez podepsaného protokolu | jde smazat; podpis podepsaného protokolu ne |
 */

uses(CleanDatabase::class);

beforeEach(function () {
    FileFixtures::bindRetention();
    Queue::fake([ScanFileObject::class]);
    app()->instance(ObjectStore::class, new MemoryObjectStore);
    $this->company = Companies::create('Hájek');
    $this->customer = People::create($this->company, 'Jana Nováková', '+420602555111');
    $this->job = Jobs::create($this->company, $this->customer);
    $member = Companies::user(['name' => 'Pavel Hájek']);
    Companies::addMember($this->company, $member);
    $this->tradesman = Actor::tradesman($this->company->id, (string) $member->id);
    $this->run = fn (Action $action, ?Actor $actor = null): Result => CompanyActions::run($this->company, $action, actor: $actor ?? $this->tradesman);
    $this->file = fn (string $subject, string $suffix, string $type = 'job', string $retention = HandoverSignatureRetention::NAME): string => app(Files::class)
        ->storeTrusted(Actor::system($this->company->id), FileFixtures::stream(FileFixtures::png($suffix)), $type, $subject, $retention);
    $this->protocolId = CompanyActions::string(($this->run)(new DraftHandoverProtocol(
        $this->job, new HandoverContent('Obklad koupelny a nová baterie.', 'Spára u vany se dodělá.'),
    ))->data['protocol_id'] ?? null, 'Protokol nevznikl.');
    $this->signature = ($this->file)($this->job, 'podpis');
    $this->protocol = fn (): HandoverProtocol => CompanyContext::run($this->company->id, fn () => HandoverProtocol::query()->findOrFail($this->protocolId));
    $this->jobStatus = fn (): string => CompanyContext::run($this->company->id, fn () => Job::query()->findOrFail($this->job)->status->value);
    $this->setStatus = fn (string $status, ?string $reason = null) => CompanyActions::run($this->company, new RunStatement(
        'update jobs set status = ?, close_reason = ? where id = ?', [$status, $reason, $this->job],
    ));
    $this->unsigned = fn (): bool => ($this->protocol)()->signed_at === null && ($this->protocol)()->version === 1;
});

it('zákazník podepíše: podpis uložen, protokol neměnný, zakázka dokončená v téže akci', function () {
    $result = ($this->run)(new SignHandoverProtocol($this->protocolId, 1, $this->signature));

    $protocol = ($this->protocol)();
    expect($result->data)->toBe(['job_id' => $this->job, 'version' => 2, 'protocol_id' => $this->protocolId])
        ->and($protocol->only(['signature_file_id', 'reservations', 'version']))->toBe([
            'signature_file_id' => $this->signature, 'reservations' => 'Spára u vany se dodělá.', 'version' => 2,
        ])
        ->and($protocol->signed_at)->not->toBeNull()
        ->and(($this->jobStatus)())->toBe('completed')
        ->and(CompanyActions::events($this->company, 'handover_protocol.signed'))->toEqual([[
            'type' => 'handover_protocol.signed', 'aggregate_id' => $this->protocolId,
            'payload' => ['job_id' => $this->job, 'signature_file_id' => $this->signature, 'has_reservations' => true],
        ]])
        ->and(array_column(CompanyActions::events($this->company, 'job.status_changed'), 'aggregate_id'))->toBe([$this->job])
        ->and(($this->run)(new EditHandoverProtocol($this->protocolId, 2, work: 'Jinak.'))->data['code'] ?? null)->toBe(HandoverProtocol::SIGNED);
});

it('výhrada zákazníka nahradí výhrady v protokolu a podpis platí; neposlaná je nechá', function () {
    $result = ($this->run)(new SignHandoverProtocol($this->protocolId, 1, $this->signature, '  Škrábanec na dveřích sprchy.  '));

    expect($result->ok())->toBeTrue()
        ->and(($this->protocol)()->reservations)->toBe('Škrábanec na dveřích sprchy.')
        ->and(($this->protocol)()->signed_at)->not->toBeNull()
        ->and(($this->jobStatus)())->toBe('completed');
});

it('bez výhrad je v události has_reservations false', function () {
    ($this->run)(new EditHandoverProtocol($this->protocolId, 1, reservations: ''));

    ($this->run)(new SignHandoverProtocol($this->protocolId, 2, $this->signature));

    expect(CompanyActions::events($this->company, 'handover_protocol.signed')[0]['payload']['has_reservations'])->toBeFalse()
        ->and(($this->protocol)()->reservations)->toBeNull();
});

it('dlouhá výhrada podpis odmítne a nic nezapíše', function () {
    $result = ($this->run)(new SignHandoverProtocol($this->protocolId, 1, $this->signature, str_repeat('a', HandoverContent::MAX_TEXT + 1)));

    expect($result->data['code'] ?? null)->toBe('invalid_reservations')
        ->and(($this->unsigned)())->toBeTrue()
        ->and(($this->jobStatus)())->toBe('enquiry');
});

it('zákazník odmítne podepsat: protokol zůstane nepodepsaný a zakázka nedokončená', function () {
    expect(($this->unsigned)())->toBeTrue()
        ->and(($this->jobStatus)())->toBe('enquiry')
        ->and(CompanyActions::events($this->company, 'job.status_changed'))->toBe([]);
});

it('už dokončenou zakázku protokol jen doloží a stav se nemění', function () {
    ($this->setStatus)('completed');

    $result = ($this->run)(new SignHandoverProtocol($this->protocolId, 1, $this->signature));

    expect($result->ok())->toBeTrue()
        ->and(($this->protocol)()->signed_at)->not->toBeNull()
        ->and(($this->jobStatus)())->toBe('completed')
        ->and(CompanyActions::events($this->company, 'job.status_changed'))->toBe([]);
});

it('druhý podpis téhož protokolu odmítne s aktuální i starou verzí a nic nezmění', function (int $version) {
    ($this->run)(new SignHandoverProtocol($this->protocolId, 1, $this->signature));
    $signedAt = ($this->protocol)()->signed_at;

    $second = ($this->run)(new SignHandoverProtocol($this->protocolId, $version, ($this->file)($this->job, 'druhý'), 'Jiná výhrada.'));

    expect($second->outcome)->toBe(Outcome::Rejected)
        ->and($second->data['code'] ?? null)->toBe(HandoverProtocol::SIGNED)
        ->and(($this->protocol)()->only(['signature_file_id', 'reservations', 'version']))->toBe([
            'signature_file_id' => $this->signature, 'reservations' => 'Spára u vany se dodělá.', 'version' => 2,
        ])
        ->and(($this->protocol)()->signed_at?->equalTo($signedAt))->toBeTrue()
        ->and(CompanyActions::events($this->company, 'handover_protocol.signed'))->toHaveCount(1);
})->with(['aktuální verze' => 2, 'stará verze' => 1]);

it('podepsat smí jen člen firmy v aplikaci: Bára, zákazník ani systém ne', function (string $who, string $code) {
    $actor = match ($who) {
        'Bára za řemeslníka' => Actor::assistantFor($this->company->id, (string) $this->tradesman->id),
        'Bára v rozhovoru se zákazníkem' => Actor::assistant($this->company->id),
        'zákazník přes odkaz' => Actor::customerLink($this->company->id, $this->customer),
        'systém' => Actor::system($this->company->id),
    };

    $result = ($this->run)(new SignHandoverProtocol($this->protocolId, 1, $this->signature), $actor);

    expect($result->ok())->toBeFalse()
        ->and(($this->unsigned)())->toBeTrue()
        ->and(($this->jobStatus)())->toBe('enquiry');
    expect($result->data['code'] ?? null)->toBe($code);
})->with([
    // Bára v rozhovoru se zákazníkem a zákazník přes odkaz narazí už na třídu `customer_never`.
    'Bára za řemeslníka' => ['Bára za řemeslníka', SignHandoverProtocol::TRADESMAN_ONLY],
    'Bára v rozhovoru se zákazníkem' => ['Bára v rozhovoru se zákazníkem', 'forbidden_for_customer'],
    'zákazník přes odkaz' => ['zákazník přes odkaz', 'forbidden_for_customer'],
    'systém' => ['systém', SignHandoverProtocol::TRADESMAN_ONLY],
]);

it('soubor podpisu musí být obrázek podpisu u téže zakázky', function (string $kind, string $code) {
    $file = match ($kind) {
        'neexistující' => (string) Str::uuid7(),
        'fotka zakázky' => ($this->file)($this->job, 'fotka', retention: 'communication'),
        'jiné zakázky' => ($this->file)(Jobs::create($this->company, People::create($this->company, 'Petr Dvořák', '+420602555333')), 'jinde'),
        'firmy bez zakázky' => ($this->file)($this->company->id, 'firma', 'company'),
    };

    $result = ($this->run)(new SignHandoverProtocol($this->protocolId, 1, $file));

    expect($result->data['code'] ?? null)->toBe($code)
        ->and(($this->unsigned)())->toBeTrue();
})->with([
    'neexistující' => ['neexistující', SignHandoverProtocol::SIGNATURE_NOT_FOUND],
    'fotka zakázky' => ['fotka zakázky', SignHandoverProtocol::NOT_A_SIGNATURE],
    'jiné zakázky' => ['jiné zakázky', SignHandoverProtocol::SIGNATURE_OF_OTHER_JOB],
    'firmy bez zakázky' => ['firmy bez zakázky', SignHandoverProtocol::SIGNATURE_OF_OTHER_JOB],
]);

it('zakázku ztracenou po založení protokolu podpis nedokončí a protokol zůstane nepodepsaný', function () {
    ($this->setStatus)('lost', 'price');

    $result = ($this->run)(new SignHandoverProtocol($this->protocolId, 1, $this->signature));

    expect($result->data['code'] ?? null)->toBe('status_final')
        ->and(($this->unsigned)())->toBeTrue()
        ->and(($this->jobStatus)())->toBe('lost');
});

it('stará verze je konflikt a nic nezapíše', function () {
    ($this->run)(new EditHandoverProtocol($this->protocolId, 1, work: 'Obklad koupelny.'));

    $result = ($this->run)(new SignHandoverProtocol($this->protocolId, 1, $this->signature));

    expect($result->outcome)->toBe(Outcome::Conflict)
        ->and(($this->protocol)()->signed_at)->toBeNull()
        ->and(($this->jobStatus)())->toBe('enquiry');
});

it('cizí firma protokol nenajde', function () {
    $other = Companies::create('Novák');

    expect(fn () => CompanyActions::run($other, new SignHandoverProtocol($this->protocolId, 1, $this->signature), actor: Actor::tradesman($other->id, (string) Str::uuid7())))
        ->toThrow(ModelNotFoundException::class)
        ->and(($this->unsigned)())->toBeTrue();
});

it('soubor podpisu, na který žádný podepsaný protokol neodkazuje, jde smazat; podpis podepsaného protokolu ne', function () {
    $orphan = ($this->file)($this->job, 'osiřelý');
    $mayDelete = fn (string $file): bool => CompanyContext::run($this->company->id, fn () => (new HandoverSignatureRetention)->mayDelete($file));
    expect($mayDelete($this->signature))->toBeTrue();

    ($this->run)(new SignHandoverProtocol($this->protocolId, 1, $this->signature));

    expect($mayDelete($this->signature))->toBeFalse()
        ->and($mayDelete(strtoupper($this->signature)))->toBeFalse()
        ->and($mayDelete($orphan))->toBeTrue();
});
