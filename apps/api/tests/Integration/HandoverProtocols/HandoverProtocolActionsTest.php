<?php

use App\Domain\Actions\Action;
use App\Domain\Actions\Actor;
use App\Domain\Actions\Outcome;
use App\Domain\Actions\Result;
use App\Domain\Company\Company;
use App\Domain\Files\Files;
use App\Domain\Files\Internal\Jobs\ScanFileObject;
use App\Domain\Files\Internal\Storage\ObjectStore;
use App\Domain\HandoverProtocols\Actions\DiscardHandoverProtocol;
use App\Domain\HandoverProtocols\Actions\DraftHandoverProtocol;
use App\Domain\HandoverProtocols\Actions\EditHandoverProtocol;
use App\Domain\HandoverProtocols\Content\HandoverContent;
use App\Domain\HandoverProtocols\HandoverProtocol;
use App\Support\Tenancy\CompanyContext;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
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
 * Předávací protokol, díl 1 (#279): datový model a doménové operace přes šev 1 (`Actions::run`). Podpis, dokončení
 * zakázky a PDF jsou další díly.
 *
 * | Situace | Výsledek |
 * |---|---|
 * | řemeslník nebo Bára za něj založí protokol s prací, výhradou a fotkami | nepodepsaný protokol, událost bez obsahu |
 * | zakázka dokončená větou | protokol jde založit (doloží ji) |
 * | zakázka ztracená nebo zrušená | odmítnuto, nic nevznikne |
 * | druhý nepodepsaný u téže zakázky | odmítnuto s ID rozpracovaného |
 * | úprava části | jen ta část, verze +1; stejná hodnota beze změny a bez události |
 * | zahození | protokol i odkazy na fotky pryč, soubory zůstanou |
 * | podepsaný | úprava i zahození odmítnuto, databáze změnu nepustí |
 * | zákazník, cizí firma, cizí fotka | odmítnuto / 404 |
 * | fotka jiné zakázky téže firmy / soubor firmy bez zakázky | odmítnuto / připojí |
 * | 31 různých fotek / 30 | odmítnuto / projde |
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
    $this->photo = fn (Company $company, string $subject, string $suffix, string $type = 'job'): string => app(Files::class)
        ->storeTrusted(Actor::system($company->id), FileFixtures::stream(FileFixtures::png($suffix)), $type, $subject, 'communication');
    $this->draft = fn (array $photos = [], ?string $reservations = null): string => CompanyActions::string(
        ($this->run)(new DraftHandoverProtocol($this->job, new HandoverContent('Obklad koupelny a nová baterie.', $reservations, $photos)))->data['protocol_id'] ?? null,
        'Protokol nevznikl.',
    );
    $this->protocol = fn (string $id): HandoverProtocol => CompanyContext::run($this->company->id, fn () => HandoverProtocol::query()->findOrFail($id));
    $this->photos = fn (string $id): array => CompanyContext::run($this->company->id, fn () => ($this->protocol)($id)->photoFileIds());
    $this->sign = fn (string $id) => CompanyActions::run($this->company, new RunStatement(
        'update handover_protocols set signed_at = now(), signature_file_id = ? where id = ?', [($this->photo)($this->company, $this->job, 'podpis'), $id],
    ));
    $this->setStatus = fn (string $status, ?string $reason = null) => CompanyActions::run($this->company, new RunStatement(
        'update jobs set status = ?, close_reason = ? where id = ?', [$status, $reason, $this->job],
    ));
});

it('založí nepodepsaný protokol s prací, výhradou a fotkami v pořadí; událost nese jen vazbu a počet fotek', function () {
    $first = ($this->photo)($this->company, $this->job, 'a');
    $second = ($this->photo)($this->company, $this->job, 'b');

    $id = ($this->draft)([$second, $first, $second], '  Spára u vany se dodělá.  ');

    $protocol = ($this->protocol)($id);
    expect($protocol->only(['job_id', 'version', 'work', 'reservations', 'signed_at']))->toBe([
        'job_id' => $this->job, 'version' => 1, 'work' => 'Obklad koupelny a nová baterie.', 'reservations' => 'Spára u vany se dodělá.', 'signed_at' => null,
    ])
        ->and(($this->photos)($id))->toBe([$second, $first])
        ->and(CompanyActions::events($this->company, 'handover_protocol.'))->toBe([
            ['type' => 'handover_protocol.drafted', 'aggregate_id' => $id, 'payload' => ['job_id' => $this->job, 'photo_count' => 2]],
        ]);
});

it('přijme nejvýš 30 různých fotek, 31. odmítne', function () {
    $photos = array_map(fn (int $i): string => ($this->photo)($this->company, $this->job, "fotka-{$i}"), range(1, HandoverContent::MAX_PHOTOS + 1));

    $over = ($this->run)(new DraftHandoverProtocol($this->job, new HandoverContent('Kotel.', null, $photos)));

    expect($over->data['code'] ?? null)->toBe('too_many_photos')
        ->and(CompanyActions::count($this->company, 'handover_protocols'))->toBe(0)
        ->and(($this->photos)(($this->draft)(array_slice($photos, 0, HandoverContent::MAX_PHOTOS))))->toHaveCount(HandoverContent::MAX_PHOTOS);
});

it('fotku jiné zakázky odmítne, soubor firmy bez zakázky připojí', function () {
    $otherJob = Jobs::create($this->company, People::create($this->company, 'Petr Dvořák', '+420602555333'));
    $foreign = ($this->photo)($this->company, $otherJob, 'jiná-zakázka');
    $companyFile = ($this->photo)($this->company, $this->company->id, 'firma', 'company');

    $rejected = ($this->run)(new DraftHandoverProtocol($this->job, new HandoverContent('Kotel.', null, [$companyFile, $foreign])));
    expect($rejected->data)->toMatchArray(['code' => HandoverContent::PHOTO_OF_OTHER_JOB, 'photo_file_ids' => [$foreign]])
        ->and(CompanyActions::count($this->company, 'handover_protocols'))->toBe(0);

    $id = ($this->draft)([$companyFile]);
    expect(($this->photos)($id))->toBe([$companyFile])
        ->and(($this->run)(new EditHandoverProtocol($id, 1, photoFileIds: [$foreign]))->data['code'] ?? null)->toBe(HandoverContent::PHOTO_OF_OTHER_JOB)
        ->and(($this->photos)($id))->toBe([$companyFile]);
});

it('Bára za řemeslníka protokol založí rovnou, zákazník ne', function () {
    $assistant = Actor::assistantFor($this->company->id, (string) $this->tradesman->id);
    $customer = Actor::customerLink($this->company->id, $this->customer);
    $content = new HandoverContent('Výměna kotle.');

    expect(($this->run)(new DraftHandoverProtocol($this->job, $content), $assistant)->ok())->toBeTrue()
        ->and(($this->run)(new DraftHandoverProtocol($this->job, $content), $customer)->ok())->toBeFalse()
        ->and(CompanyActions::count($this->company, 'handover_protocols'))->toBe(1);
});

it('u zakázky dokončené větou protokol vznikne, u ztracené a zrušené ne', function (string $status, ?string $reason, bool $allowed) {
    ($this->setStatus)($status, $reason);

    $result = ($this->run)(new DraftHandoverProtocol($this->job, new HandoverContent('Výměna kotle.')));

    expect($result->ok())->toBe($allowed)
        ->and(CompanyActions::count($this->company, 'handover_protocols'))->toBe($allowed ? 1 : 0);
    if (! $allowed) {
        expect($result->outcome)->toBe(Outcome::Rejected)->and($result->data['code'])->toBe(DraftHandoverProtocol::JOB_CLOSED);
    }
})->with([
    'dokončená' => ['completed', null, true],
    'ztracená' => ['lost', 'price', false],
    'zrušená' => ['cancelled', 'customer_cancelled', false],
]);

it('databáze sama nepustí druhý nepodepsaný protokol téže zakázky', function () {
    ($this->draft)();

    expect(fn () => CompanyActions::run($this->company, new RunStatement(
        "insert into handover_protocols (id, company_id, job_id, work) values (?, ?, ?, 'Kotel.')", [(string) Str::uuid7(), $this->company->id, $this->job],
    )))->toThrow(QueryException::class, 'handover_protocols_one_unsigned');
});

it('druhý nepodepsaný protokol téže zakázky odmítne s ID rozpracovaného; po podpisu jde založit další', function () {
    $id = ($this->draft)();

    $second = ($this->run)(new DraftHandoverProtocol($this->job, new HandoverContent('Ještě jednou.')));
    expect($second->data)->toMatchArray(['code' => DraftHandoverProtocol::UNSIGNED_EXISTS, 'protocol_id' => $id]);

    ($this->sign)($id);
    expect(($this->run)(new DraftHandoverProtocol($this->job, new HandoverContent('Druhá etapa.')))->ok())->toBeTrue();
});

it('obsah mimo meze odmítne a nic nezapíše', function (HandoverContent $content, string $code) {
    $result = ($this->run)(new DraftHandoverProtocol($this->job, $content));

    expect($result->data['code'] ?? null)->toBe($code)
        ->and(CompanyActions::count($this->company, 'handover_protocols'))->toBe(0);
})->with([
    'prázdná práce' => [new HandoverContent('   '), 'invalid_work'],
    'dlouhá práce' => [new HandoverContent(str_repeat('a', HandoverContent::MAX_TEXT + 1)), 'invalid_work'],
    'dlouhé výhrady' => [new HandoverContent('Kotel.', str_repeat('a', HandoverContent::MAX_TEXT + 1)), 'invalid_reservations'],
    'neexistující fotka' => [new HandoverContent('Kotel.', null, [(string) Str::uuid7()]), 'photo_not_found'],
]);

it('úprava změní jen poslanou část a posune verzi; prázdné výhrady je smažou', function () {
    $photo = ($this->photo)($this->company, $this->job, 'a');
    $id = ($this->draft)([$photo], 'Spára u vany.');

    $result = ($this->run)(new EditHandoverProtocol($id, 1, work: 'Obklad koupelny.', reservations: ''));

    expect($result->data)->toMatchArray(['protocol_id' => $id, 'version' => 2, 'unchanged' => false])
        ->and(($this->protocol)($id)->only(['work', 'reservations', 'version']))->toBe(['work' => 'Obklad koupelny.', 'reservations' => null, 'version' => 2])
        ->and(($this->photos)($id))->toBe([$photo])
        ->and(CompanyActions::events($this->company, 'handover_protocol.edited')[0]['payload'])->toEqual([
            'job_id' => $this->job, 'fields' => ['work', 'reservations'], 'photo_count' => 1,
        ]);
});

it('poslané fotky nahradí dosavadní', function () {
    $old = ($this->photo)($this->company, $this->job, 'a');
    $new = ($this->photo)($this->company, $this->job, 'b');
    $id = ($this->draft)([$old]);

    ($this->run)(new EditHandoverProtocol($id, 1, photoFileIds: [$new]));

    expect(($this->photos)($id))->toBe([$new])
        ->and(CompanyActions::events($this->company, 'handover_protocol.edited')[0]['payload']['fields'])->toBe(['photos']);
});

it('stejná hodnota není změna: verze zůstane a událost nevznikne', function () {
    $id = ($this->draft)();

    $result = ($this->run)(new EditHandoverProtocol($id, 1, work: ' Obklad koupelny a nová baterie. '));

    expect($result->data)->toMatchArray(['unchanged' => true, 'version' => 1])
        ->and(CompanyActions::events($this->company, 'handover_protocol.edited'))->toBe([]);
});

it('úprava bez části a se starou verzí neprojde', function () {
    $id = ($this->draft)();
    ($this->run)(new EditHandoverProtocol($id, 1, work: 'Nová práce.'));

    expect(($this->run)(new EditHandoverProtocol($id, 2))->data['code'] ?? null)->toBe('nothing_to_edit')
        ->and(($this->run)(new EditHandoverProtocol($id, 1, work: 'Pozdě.'))->outcome)->toBe(Outcome::Conflict)
        ->and(($this->protocol)($id)->work)->toBe('Nová práce.');
});

it('zákazník protokol neupraví ani nezahodí a zahození se starou verzí neprojde', function () {
    $id = ($this->draft)();
    ($this->run)(new EditHandoverProtocol($id, 1, work: 'Nová práce.'));
    $customer = Actor::customerLink($this->company->id, $this->customer);

    expect(($this->run)(new EditHandoverProtocol($id, 2, work: 'Zákazník.'), $customer)->ok())->toBeFalse()
        ->and(($this->run)(new DiscardHandoverProtocol($id, 2), $customer)->ok())->toBeFalse()
        ->and(($this->run)(new DiscardHandoverProtocol($id, 1))->outcome)->toBe(Outcome::Conflict)
        ->and(($this->protocol)($id)->only(['work', 'version']))->toBe(['work' => 'Nová práce.', 'version' => 2]);
});

it('zahození smaže protokol i odkazy na fotky, soubory zůstanou', function () {
    $photo = ($this->photo)($this->company, $this->job, 'a');
    $id = ($this->draft)([$photo]);

    $result = ($this->run)(new DiscardHandoverProtocol($id, 1));

    expect($result->ok())->toBeTrue()
        ->and(CompanyActions::count($this->company, 'handover_protocols'))->toBe(0)
        ->and(CompanyActions::count($this->company, 'handover_protocol_photos'))->toBe(0)
        ->and(CompanyContext::run($this->company->id, fn () => DB::table('files')->where('id', $photo)->exists()))->toBeTrue()
        ->and(CompanyActions::events($this->company, 'handover_protocol.discarded'))->toBe([
            ['type' => 'handover_protocol.discarded', 'aggregate_id' => $id, 'payload' => ['job_id' => $this->job]],
        ]);
});

it('podepsaný protokol nejde upravit ani zahodit a databáze změnu nepustí', function () {
    $photo = ($this->photo)($this->company, $this->job, 'a');
    $id = ($this->draft)([$photo]);
    ($this->sign)($id);

    expect(($this->run)(new EditHandoverProtocol($id, 1, work: 'Jinak.'))->data['code'] ?? null)->toBe(HandoverProtocol::SIGNED)
        ->and(($this->run)(new DiscardHandoverProtocol($id, 1))->data['code'] ?? null)->toBe(HandoverProtocol::SIGNED)
        ->and(fn () => CompanyActions::run($this->company, new RunStatement("update handover_protocols set work = 'Jinak.' where id = ?", [$id])))
        ->toThrow(QueryException::class, 'signed_handover_protocol_is_immutable')
        ->and(fn () => CompanyActions::run($this->company, new RunStatement('delete from handover_protocol_photos where protocol_id = ?', [$id])))
        ->toThrow(QueryException::class, 'signed_handover_photos_are_immutable')
        ->and(fn () => CompanyActions::run($this->company, new RunStatement(
            'insert into handover_protocol_photos (id, company_id, protocol_id, file_id, position) values (?, ?, ?, ?, 2)',
            [(string) Str::uuid7(), $this->company->id, $id, ($this->photo)($this->company, $this->job, 'b')],
        )))->toThrow(QueryException::class, 'signed_handover_photos_are_immutable')
        ->and(($this->protocol)($id)->work)->toBe('Obklad koupelny a nová baterie.');
});

it('protokol nevznikne podepsaný a podpis bez souboru databáze odmítne', function () {
    $id = ($this->draft)();

    expect(fn () => CompanyActions::run($this->company, new RunStatement('update handover_protocols set signed_at = now() where id = ?', [$id])))
        ->toThrow(QueryException::class, 'handover_protocols_signature_check')
        ->and(fn () => CompanyActions::run($this->company, new RunStatement(
            "insert into handover_protocols (id, company_id, job_id, work, signed_at, signature_file_id) values (?, ?, ?, 'Kotel.', now(), ?)",
            [(string) Str::uuid7(), $this->company->id, $this->job, ($this->photo)($this->company, $this->job, 'p')],
        )))->toThrow(QueryException::class, 'handover_protocol_must_start_unsigned');
});

it('databáze nepustí přesun protokolu ani fotky k jiné zakázce či protokolu', function () {
    $id = ($this->draft)([($this->photo)($this->company, $this->job, 'a')]);
    $otherJob = Jobs::create($this->company, $this->customer);
    $otherId = CompanyActions::string(($this->run)(new DraftHandoverProtocol($otherJob, new HandoverContent('Kotel.')))->data['protocol_id'] ?? null, 'Protokol nevznikl.');

    expect(fn () => CompanyActions::run($this->company, new RunStatement('update handover_protocols set job_id = ? where id = ?', [$otherJob, $id])))
        ->toThrow(QueryException::class, 'handover_protocol_identity_is_immutable')
        ->and(fn () => CompanyActions::run($this->company, new RunStatement('update handover_protocol_photos set protocol_id = ? where protocol_id = ?', [$otherId, $id])))
        ->toThrow(QueryException::class, 'handover_photo_identity_is_immutable');
});

it('cizí firma protokol ani zakázku nenajde a cizí fotku nepřipojí', function () {
    $other = Companies::create('Novák');
    $otherJob = Jobs::create($other, People::create($other, 'Petr Dvořák', '+420602555222'));
    $foreignPhoto = ($this->photo)($other, $otherJob, 'cizí');
    $id = ($this->draft)();
    $asOther = fn (Action $action): Result => CompanyActions::run($other, $action, actor: Actor::tradesman($other->id, (string) Str::uuid7()));

    expect(fn () => $asOther(new DraftHandoverProtocol($this->job, new HandoverContent('Kotel.'))))->toThrow(ModelNotFoundException::class)
        ->and(fn () => $asOther(new EditHandoverProtocol($id, 1, work: 'Cizí.')))->toThrow(ModelNotFoundException::class)
        ->and(fn () => $asOther(new DiscardHandoverProtocol($id, 1)))->toThrow(ModelNotFoundException::class)
        ->and(($this->run)(new EditHandoverProtocol($id, 1, photoFileIds: [$foreignPhoto]))->data['code'] ?? null)->toBe('photo_not_found')
        ->and(fn () => CompanyActions::run($this->company, new RunStatement(
            'insert into handover_protocol_photos (id, company_id, protocol_id, file_id, position) values (?, ?, ?, ?, 1)',
            [(string) Str::uuid7(), $this->company->id, $id, $foreignPhoto],
        )))->toThrow(QueryException::class, 'foreign key');
});

it('RLS skryje nové tabulky cizí firmě i bez kontextu', function (string $table) {
    $photo = ($this->photo)($this->company, $this->job, 'a');
    ($this->draft)([$photo]);
    $other = Companies::create('Novák');

    expect(CompanyActions::count($this->company, $table))->toBe(1)
        ->and(CompanyActions::count($other, $table))->toBe(0)
        ->and(DB::table($table)->count())->toBe(0);
    $rls = DB::selectOne('select relrowsecurity, relforcerowsecurity from pg_class where relname = ?', [$table]);
    expect($rls->relrowsecurity)->toBeTrue()->and($rls->relforcerowsecurity)->toBeTrue();
})->with(['handover_protocols', 'handover_protocol_photos']);
