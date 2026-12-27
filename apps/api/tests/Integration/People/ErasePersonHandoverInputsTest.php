<?php

use App\Domain\Actions\Action;
use App\Domain\Actions\Actor;
use App\Domain\Actions\Outcome;
use App\Domain\Company\Company;
use App\Domain\Files\Files;
use App\Domain\Files\Internal\Jobs\ScanFileObject;
use App\Domain\Files\Internal\Storage\ObjectStore;
use App\Domain\HandoverProtocols\Actions\DiscardHandoverProtocol;
use App\Domain\HandoverProtocols\Actions\DraftHandoverProtocol;
use App\Domain\HandoverProtocols\Actions\EditHandoverProtocol;
use App\Domain\HandoverProtocols\Actions\SignHandoverProtocol;
use App\Domain\HandoverProtocols\Content\HandoverContent;
use App\Domain\HandoverProtocols\HandoverProtocol;
use App\Domain\HandoverProtocols\Signing\HandoverSignatureRetention;
use App\Domain\Jobs\Actions\ChangeJobCustomer;
use App\Domain\People\Actions\ErasePerson;
use App\Support\Tenancy\CompanyContext;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Str;
use Tests\Support\CleanDatabase;
use Tests\Support\Companies;
use Tests\Support\CompanyActions;
use Tests\Support\Files\FileFixtures;
use Tests\Support\Files\MemoryObjectStore;
use Tests\Support\Jobs;
use Tests\Support\People;

/*
 * Šev 1 (#1570, díl „předávací protokoly“): redakce vstupů příkazů protokolu přes `ErasePerson`.
 *
 * | Vstup příkazu | Po výmazu zákazníka |
 * |---|---|
 * | obsah založeného protokolu, popis práce a výhrady z úpravy a z podpisu, i zahozeného, podepsaného a neprovedené | pole `null` |
 * | ID, verze, soubor podpisu, seznam fotek, výsledek a důvod | beze změny |
 * | podepsaný protokol s výhradami, podpisem a časem | beze změny |
 * | zakázka přepsaná na jiného zákazníka | pole `null` jen u vstupů z doby vymazaného |
 * | příkaz k protokolu vymazaného, který přijde až po výmazu a neprojde | uloží se bez textu |
 * | jiný zákazník, jiná firma | beze změny |
 */

uses(CleanDatabase::class);

beforeEach(function () {
    FileFixtures::bindRetention();
    Queue::fake([ScanFileObject::class]);
    app()->instance(ObjectStore::class, new MemoryObjectStore);
    [$this->company, $this->other] = Companies::two();
    $this->run = fn (Action $action, ?Company $company = null) => CompanyActions::run($company ?? $this->company, $action, actor: Actor::tradesman(($company ?? $this->company)->id, (string) Str::uuid7()));
    $this->ok = function (Action $action, ?Company $company = null): array {
        $result = ($this->run)($action, $company);
        expect($result->ok())->toBeTrue($action::class.': '.($result->reason ?? ''));

        return $result->data;
    };
    $this->draft = fn (string $job, string $name, ?Company $company = null): string => (string) ($this->ok)(new DraftHandoverProtocol($job, new HandoverContent("Koupelna {$name}.", "Spára u {$name}.")), $company)['protocol_id'];
    $this->inputs = fn (?Company $company = null): array => CompanyContext::run(($company ?? $this->company)->id, fn () => DB::table('action_invocations')
        ->whereIn('command_type', [DraftHandoverProtocol::class, EditHandoverProtocol::class, SignHandoverProtocol::class])->orderBy('id')->get()
        ->mapWithKeys(fn (object $row) => [$row->id => [
            'type' => $row->command_type, 'input' => json_decode($row->input, true), 'outcome' => $row->outcome, 'result' => $row->result, 'reason' => $row->reason,
        ]])->all());
    $this->signature = fn (string $job, string $name, ?Company $company = null): string => app(Files::class)
        ->storeTrusted(Actor::system(($company ?? $this->company)->id), FileFixtures::stream(FileFixtures::png("podpis {$name}")), 'job', $job, HandoverSignatureRetention::NAME);
    // Zahozený, podepsaný a rozpracovaný protokol a neprovedené pokusy; vrátí ID podepsaného.
    $this->words = function (string $job, string $name, ?Company $company = null): string {
        $company ??= $this->company;
        $discarded = ($this->draft)($job, $name, $company);
        ($this->ok)(new EditHandoverProtocol($discarded, 1, work: "Obklad {$name}."), $company);
        ($this->ok)(new DiscardHandoverProtocol($discarded, 2), $company);
        $signed = ($this->draft)($job, $name, $company);
        ($this->ok)(new EditHandoverProtocol($signed, 1, reservations: "Baterie {$name}."), $company);
        $signature = ($this->signature)($job, $name, $company);
        ($this->ok)(new SignHandoverProtocol($signed, 2, $signature, "Škrábanec, {$name}."), $company);
        expect(($this->run)(new SignHandoverProtocol($signed, 3, $signature, "Znovu {$name}."), $company)->outcome)->toBe(Outcome::Rejected);
        ($this->draft)($job, $name, $company);
        expect(($this->run)(new DraftHandoverProtocol($job, new HandoverContent("Druhý {$name}.")), $company)->outcome)->toBe(Outcome::Rejected);

        return $signed;
    };
    $this->redacted = fn (array $row): array => [...$row, 'input' => [...$row['input'], ...array_fill_keys($row['type']::personalInput(), null)]];
});

it('popis práce a výhrady zmizí ze vstupů u vymazaného i sloučeného, podepsaný protokol zůstane celý', function () {
    $from = People::create($this->company, 'Jana H.', '+420777000222');
    $into = People::create($this->company, 'Jana Horáková', '+420777000111');
    $signed = ($this->words)(Jobs::create($this->company, $into), 'Horákové');
    ($this->words)(Jobs::create($this->company, $from), 'Horákové');
    $theirOwn = ($this->inputs)();
    ($this->words)(Jobs::create($this->company, People::create($this->company, 'Petr Malý', '+420777000333')), 'Malého');
    ($this->words)(Jobs::create($this->other, People::create($this->other, 'Jana Horáková', '+420777000111')), 'Horákové', $this->other);
    People::merge($this->company, $from, $into);
    [$before, $foreign] = [($this->inputs)(), ($this->inputs)($this->other)];
    $protocol = fn (): array => CompanyContext::run($this->company->id, fn () => HandoverProtocol::query()->findOrFail($signed)->getAttributes());
    $evidence = $protocol();
    expect($evidence)->toMatchArray(['work' => 'Koupelna Horákové.', 'reservations' => 'Škrábanec, Horákové.'])
        ->and($evidence['signed_at'])->not->toBeNull();

    ($this->ok)(new ErasePerson($into));

    $after = ($this->inputs)();
    expect(array_intersect_key($after, $theirOwn))->toHaveCount(16)
        ->toEqual(array_map($this->redacted, array_intersect_key($before, $theirOwn)))
        ->and(json_encode(array_intersect_key($after, $theirOwn), JSON_UNESCAPED_UNICODE))->not->toContain('Horákové')
        ->and(array_diff_key($after, $theirOwn))->toBe(array_diff_key($before, $theirOwn))
        ->and(($this->inputs)($this->other))->toBe($foreign)
        ->and($protocol())->toBe($evidence);
});

it('u zakázky přepsané na jiného zákazníka zmizí jen vstupy z doby, kdy byla vymazaného', function () {
    $erased = People::create($this->company, 'Jana Horáková', '+420777000111');
    $job = Jobs::create($this->company, People::create($this->company, 'Eva Tichá', '+420777000444'));
    $move = fn (string $customer) => ($this->ok)(new ChangeJobCustomer($job, $customer, Jobs::load($this->company, $job)->version));
    $protocol = ($this->draft)($job, 'Tiché');
    $move($erased);
    ($this->ok)(new EditHandoverProtocol($protocol, 1, work: 'Obklad Horákové.'));
    expect(($this->run)(new SignHandoverProtocol($protocol, 2, (string) Str::uuid7(), 'Výhrada Horákové.'))->ok())->toBeFalse()
        ->and(($this->run)(new DraftHandoverProtocol($job, new HandoverContent('Znovu Horákové.')))->ok())->toBeFalse();
    $hers = array_slice(array_keys(($this->inputs)()), 1);
    $move(People::create($this->company, 'Petr Malý', '+420777000333'));
    ($this->ok)(new EditHandoverProtocol($protocol, 2, work: 'Obklad Malého.'));
    ($this->ok)(new SignHandoverProtocol($protocol, 3, ($this->signature)($job, 'Malý'), 'Výhrada Malého.'));
    $before = ($this->inputs)();
    expect(array_last($before)['input']['reservations'])->toBe('Výhrada Malého.');

    ($this->ok)(new ErasePerson($erased));

    $expected = $before;
    foreach ($hers as $id) {
        $expected[$id] = ($this->redacted)($before[$id]);
    }
    expect($hers)->toHaveCount(3)->and(($this->inputs)())->toEqual($expected);
});

it('příkaz k protokolu vymazaného, který neprojde až po výmazu, se uloží bez textu', function () {
    $customer = People::create($this->company, 'Jana Horáková', '+420777000111');
    $job = Jobs::create($this->company, $customer);
    $signed = ($this->words)($job, 'Horákové');
    ($this->ok)(new ErasePerson($customer));
    $before = ($this->inputs)();

    foreach ([
        new SignHandoverProtocol($signed, 3, (string) Str::uuid7(), 'Výhrada Horákové.'),
        new EditHandoverProtocol($signed, 3, 'Obklad Horákové.', 'Spára Horákové.'),
        new DraftHandoverProtocol($job, new HandoverContent('', 'Spára Horákové.')),
    ] as $action) {
        expect(($this->run)($action)->outcome)->toBe(Outcome::Rejected, $action::class);
    }

    $late = array_diff_key(($this->inputs)(), $before);
    expect($late)->toHaveCount(3)->toEqual(array_map($this->redacted, $late));
});
