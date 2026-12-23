<?php

use App\Domain\Actions\Action;
use App\Domain\Actions\Actor;
use App\Domain\Actions\IdempotencyKeyConflict;
use App\Domain\Actions\Outcome;
use App\Domain\Company\Company;
use App\Domain\Jobs\Actions\AddJobContact;
use App\Domain\Jobs\Actions\AdvanceJobStatus;
use App\Domain\Jobs\Actions\ChangeJobCustomer;
use App\Domain\Jobs\Actions\CreateJob;
use App\Domain\Jobs\Actions\KeepEnquiryBrief;
use App\Domain\Jobs\Actions\OpenEnquiry;
use App\Domain\Jobs\Actions\OverrideJobStatus;
use App\Domain\Jobs\Actions\RenameJob;
use App\Domain\Jobs\Actions\SetJobSite;
use App\Domain\Jobs\Briefs\BriefSide;
use App\Domain\Jobs\CloseReason;
use App\Domain\Jobs\JobSite;
use App\Domain\Jobs\JobStatus;
use App\Domain\Memories\Actions\RememberMemory;
use App\Domain\People\Actions\ErasePerson;
use App\Domain\People\Merge\UnmergedPerson;
use App\Support\Tenancy\CompanyContext;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\Support\Companies;
use Tests\Support\CompanyActions;
use Tests\Support\Jobs;
use Tests\Support\People;
use Tests\Support\Rooms;

/*
 * Šev 1 (#1570, díl „vstupy akcí“, zakázky): redakce `action_invocations.input` přes `ErasePerson`.
 *
 * | Vstup příkazu | Po výmazu zákazníka |
 * |---|---|
 * | název (`CreateJob`, `RenameJob`), adresa a místa (`CreateJob`, `SetJobSite`), zápis poptávky (`KeepEnquiryBrief`) | pole `null` |
 * | poznámka k uzavření (`CreateJob`, `OverrideJobStatus`, `AdvanceJobStatus`), poznámka ke kontaktu (`AddJobContact`) | pole `null` |
 * | totéž u zakázky sloučeného, u odmítnutého pokusu a s ID zakázky velkými písmeny | pole `null` |
 * | název poptávky z rozhovoru (`OpenEnquiry`), i sloučeného, odmítnuté stropem a po přechodu k jinému zákazníkovi | pole `null` |
 * | zápis, který přišel až po výmazu a skončil `person_erased` | uloží se už bez textu, opakování se stejným klíčem dostane totéž odmítnutí |
 * | ID, stav, důvod uzavření, strana zápisu, verze, výsledek a důvod odmítnutí | beze změny |
 * | poznámka ke kontaktu u cizí zakázky, kde je vymazaný jen kontaktní osobou | `null`, ostatní vstupy té zakázky beze změny |
 * | vstupy k zakázkám jiného zákazníka, jiná firma | beze změny |
 */

const JOB_INPUT_COMMANDS = [
    CreateJob::class, OpenEnquiry::class, RenameJob::class, SetJobSite::class, KeepEnquiryBrief::class, OverrideJobStatus::class, AdvanceJobStatus::class, AddJobContact::class,
];

function eraseForInputs(Company $company, string $personId): void
{
    $result = CompanyActions::run($company, new ErasePerson($personId), actor: Actor::tradesman($company->id, (string) Str::uuid7()));

    expect($result->ok())->toBeTrue($result->reason ?? '');
}

/**
 * Záznamy příkazů zakázek firmy bez `updated_at`, podle ID.
 *
 * @return array<string, array{type: string, input: array<string, mixed>, outcome: string, result: mixed, reason: mixed}>
 */
function jobInvocations(Company $company): array
{
    return CompanyContext::run($company->id, fn () => DB::table('action_invocations')->whereIn('command_type', JOB_INPUT_COMMANDS)->orderBy('id')->get()
        ->mapWithKeys(fn (object $row) => [$row->id => [
            'type' => $row->command_type, 'input' => json_decode($row->input, true), 'outcome' => $row->outcome, 'result' => $row->result, 'reason' => $row->reason,
        ]])->all());
}

/** Zakázka zákazníka, na kterou sáhl každý příkaz s volným textem; skončí ztracená. Druhá vznikla rovnou uzavřená. */
function talkativeJob(Company $company, string $customer, string $name): string
{
    $closed = Jobs::asTradesman($company, new CreateJob($customer, "Plot {$name}", status: JobStatus::Lost, closeReason: CloseReason::Price, closeNote: "{$name} si to rozmyslel."));
    $created = Jobs::asTradesman($company, new CreateJob($customer, "Koupelna {$name}", new JobSite("{$name}, Lipová 12")));
    expect([$closed->ok(), $created->ok()])->toBe([true, true], ($closed->reason ?? '').($created->reason ?? ''));
    $job = CompanyActions::string($created->data['job_id'] ?? null, 'Akce nevrátila ID zakázky.');
    static $neighbours = 0;
    $neighbour = People::create($company, "Soused {$name}", '+420606'.str_pad((string) ++$neighbours, 6, '0', STR_PAD_LEFT));
    $version = fn () => Jobs::load($company, $job)->version;
    foreach ([
        fn () => new RenameJob($job, "Kuchyň {$name}", $version()),
        fn () => new SetJobSite($job, "{$name}, Dlouhá 3", offeredPlaceIds: ['place-1']),
        fn () => new SetJobSite($job, null, 'place-1'),
        fn () => new KeepEnquiryBrief($job, "{$name} chce kuchyň.", "{$name} pošle fotky.", BriefSide::Customer),
        // ID zakázky od modelu může přijít velkými písmeny.
        fn () => new KeepEnquiryBrief(strtoupper($job), "{$name} platí pozdě.", '', BriefSide::Company),
        fn () => new AddJobContact($job, $neighbour, "soused, zná {$name}"),
        fn () => new OverrideJobStatus($job, JobStatus::Lost, $version(), CloseReason::Price, "{$name} našel levnějšího."),
    ] as $action) {
        $command = $action();
        $result = Jobs::asTradesman($company, $command);
        expect($result->ok())->toBeTrue($command::class.': '.($result->reason ?? ''));
    }
    // Odmítnuté pokusy text nesou taky: uzavřená zakázka další uzavření ani zápis poptávky nepřijme.
    foreach ([
        new AdvanceJobStatus($job, JobStatus::Cancelled, CloseReason::Other, "{$name} nebere telefon."),
        new KeepEnquiryBrief($job, "{$name} se ozval znovu.", '', BriefSide::Customer),
        new CreateJob($customer, "Garáž {$name}", new JobSite('')),
    ] as $action) {
        expect(CompanyActions::run($company, $action)->outcome)->toBe(Outcome::Rejected, $action::class);
    }

    return $job;
}

/** Vstupy bez polí s osobními údaji: co má po redakci zůstat stejné. */
function withoutPersonalFields(array $invocations): array
{
    return array_map(function (array $invocation) {
        /** @var class-string<Action> $type */
        $type = $invocation['type'];
        $invocation['input'] = array_diff_key($invocation['input'], array_flip($type::personalInput()));

        return $invocation;
    }, $invocations);
}

it('vstupy příkazů k zakázkám vymazaného i sloučeného nenesou text ani adresu, vstupy jiných zůstanou', function () {
    [$a, $b] = Companies::two();
    $from = People::create($a, 'Jana H.', '+420777000222');
    $into = People::create($a, 'Jana Horáková', '+420777000111');
    $other = People::create($a, 'Petr Malý', '+420777000333');
    $erasedJobs = [talkativeJob($a, $from, 'Horák'), talkativeJob($a, $into, 'Horák')];
    $theirOwn = jobInvocations($a);
    $otherJob = talkativeJob($a, $other, 'Malý');
    talkativeJob($b, People::create($b, 'Jana Horáková', '+420777000111'), 'Horák');
    People::merge($a, $from, $into);
    $before = jobInvocations($a);
    $theirs = jobInvocations($b);

    eraseForInputs($a, $into);

    $after = jobInvocations($a);
    $kept = array_diff_key($before, $theirOwn);
    $redacted = array_diff_key($after, $kept);
    expect(array_keys($after))->toBe(array_keys($before))
        ->and(array_intersect_key($after, $kept))->toBe($kept)
        ->and(count($kept))->toBe(12)
        ->and(count($redacted))->toBe(24)
        // Zbytek vstupu, výsledek i důvod zůstávají jako auditní stopa.
        ->and(withoutPersonalFields($redacted))->toBe(withoutPersonalFields(array_diff_key($before, $kept)))
        ->and(json_encode($redacted, JSON_UNESCAPED_UNICODE))->not->toContain('Horák')->not->toContain('Lipová')->not->toContain('Dlouhá')->not->toContain('place-1')
        ->and(jobInvocations($b))->toBe($theirs);
    foreach ($redacted as $invocation) {
        foreach ($invocation['type']::personalInput() as $field) {
            expect($invocation['input'])->toHaveKey($field)
                ->and($invocation['input'][$field])->toBeNull("{$invocation['type']}.{$field}");
        }
    }
    expect(Jobs::load($a, $otherJob)->title)->toBe('Kuchyň Malý')
        ->and(array_map(fn (string $job) => Jobs::load($a, $job)->title, $erasedJobs))->toBe(['Zakázka', 'Zakázka']);
});

it('kde je vymazaný jen kontaktní osobou, zmizí ze vstupů jen poznámka k němu', function () {
    [$a] = Companies::two();
    $erased = People::create($a, 'Jana Horáková', '+420777000111');
    $neighbour = People::create($a, 'Eva Tichá', '+420777000444');
    $job = talkativeJob($a, People::create($a, 'Petr Malý', '+420777000333'), 'Malý');
    expect(Jobs::asTradesman($a, new AddJobContact($job, $erased, 'manželka, Horáková'))->ok())->toBeTrue()
        ->and(Jobs::asTradesman($a, new AddJobContact($job, $neighbour, 'má klíče'))->ok())->toBeTrue();
    $before = jobInvocations($a);

    eraseForInputs($a, $erased);

    $after = jobInvocations($a);
    $changed = array_filter($after, fn (array $invocation, string $id) => $invocation !== $before[$id], ARRAY_FILTER_USE_BOTH);
    expect(array_column($changed, 'input'))->toEqual([['jobId' => $job, 'personId' => $erased, 'note' => null]])
        ->and(json_encode($after, JSON_UNESCAPED_UNICODE))->not->toContain('Horáková')->toContain('má klíče');
});

it('založení zakázky se rediguje podle zakázky i podle zákazníka, pro kterého vznikla', function () {
    [$a] = Companies::two();
    $erased = People::create($a, 'Jana Horáková', '+420777000111');
    $other = People::create($a, 'Petr Malý', '+420777000333');
    $third = People::create($a, 'Eva Tichá', '+420777000444');
    $left = Jobs::create($a, $erased, 'Plot Horákové');
    $came = Jobs::create($a, $other, 'Koupelna pro Horákovou');
    Jobs::create($a, $third, 'Střecha Tiché');
    foreach ([[$left, $other], [$came, $erased]] as [$job, $customer]) {
        expect(Jobs::asTradesman($a, new ChangeJobCustomer($job, $customer, Jobs::load($a, $job)->version))->ok())->toBeTrue();
    }

    eraseForInputs($a, $erased);

    $created = array_filter(jobInvocations($a), fn (array $invocation) => $invocation['type'] === CreateJob::class);
    expect(array_column(array_column($created, 'input'), 'title', 'customerPersonId'))->toBe([$erased => null, $other => null, $third => 'Střecha Tiché']);
});

it('název poptávky z rozhovoru se rediguje podle zakázky, zákazníka i u sloučeného a odmítnutého pokusu', function () {
    [$a] = Companies::two();
    $from = People::create($a, 'Jana H.', '+420777000222');
    $into = People::create($a, 'Jana Horáková', '+420777000111');
    $other = People::create($a, 'Petr Malý', '+420777000333');
    $room = (string) Rooms::sms($a, '+420777000999')->roomId;
    $open = fn (string $customer, string $title) => CompanyActions::run($a, new OpenEnquiry($customer, $title, 'sms', $room, 'seed'), actor: Actor::assistant($a->id));
    foreach (range(1, OpenEnquiry::PER_DAY) as $i) {
        expect($open($into, "Plot Horákové {$i}")->ok())->toBeTrue();
    }
    expect($open($into, 'Plot Horákové nad strop')->rejectionCode(''))->toBe(OpenEnquiry::LIMIT_REACHED)
        ->and($open($from, 'Plot Horákové před sloučením')->ok())->toBeTrue();
    $came = $open($other, 'Koupelna pro Horákovou');
    expect($came->ok())->toBeTrue()
        ->and($open($other, 'Střecha Malého')->ok())->toBeTrue();
    $job = CompanyActions::string($came->data['job_id'] ?? null, 'Akce nevrátila ID zakázky.');
    expect(Jobs::asTradesman($a, new ChangeJobCustomer($job, $into, Jobs::load($a, $job)->version))->ok())->toBeTrue();
    People::merge($a, $from, $into);
    $before = jobInvocations($a);

    eraseForInputs($a, $into);

    $after = array_values(jobInvocations($a));
    expect(array_map(fn (array $invocation) => $invocation['input']['title'], $after))->toBe([null, null, null, null, null, null, 'Střecha Malého'])
        ->and(array_values(withoutPersonalFields($after)))->toBe(array_values(withoutPersonalFields($before)));
});

it('zápis po výmazu se uloží už bez textu a opakování se stejným klíčem dostane totéž odmítnutí', function () {
    [$a] = Companies::two();
    $erased = People::create($a, 'Jana Horáková', '+420777000111');
    $job = Jobs::create($a, $erased);
    eraseForInputs($a, $erased);
    $version = Jobs::load($a, $job)->version;
    $rename = new RenameJob($job, 'Koupelna Horákové', $version);
    $inputs = fn (string $type) => CompanyContext::run($a->id, fn () => DB::table('action_invocations')->where('command_type', $type)->orderBy('id')->pluck('input')
        ->map(fn (string $input) => json_decode($input, true))->all());

    foreach ([
        $rename, $rename,
        new SetJobSite($job, 'Lipová 12, Kolín', offeredPlaceIds: ['place-1']),
        new RememberMemory('person', $erased, 'fact', 'Horáková platí pozdě.', 'said'),
    ] as $action) {
        expect(Jobs::run($a, $action, 'po-vymazu:'.$action::class, Actor::tradesman($a->id, $erased))->rejectionCode(''))->toBe(UnmergedPerson::ERASED);
    }

    $kept = ['jobId' => $job, 'title' => null, 'expectedVersion' => $version];
    expect($inputs(RenameJob::class))->toEqual([$kept, $kept])
        ->and($inputs(SetJobSite::class))->toEqual([['jobId' => $job, 'address' => null, 'placeId' => null, 'offeredPlaceIds' => null]])
        ->and($inputs(RememberMemory::class))->toBe([[]])
        // Klíč dál patří jednomu příkazu: jiná zakázka pod ním neprojde.
        ->and(fn () => Jobs::run($a, new RenameJob((string) Str::uuid7(), 'Jiná', $version), 'po-vymazu:'.RenameJob::class, Actor::tradesman($a->id, $erased)))
        ->toThrow(IdempotencyKeyConflict::class);
});

it('jiné odmítnutí než u vymazaného vstup nemění', function () {
    [$a] = Companies::two();
    $job = Jobs::create($a, People::create($a, 'Petr Malý', '+420777000333'));

    expect(Jobs::asTradesman($a, new RenameJob($job, '', 1))->outcome)->toBe(Outcome::Rejected)
        ->and(array_column(jobInvocations($a), 'input')[1])->toEqual(['jobId' => $job, 'title' => '', 'expectedVersion' => 1]);
});

it('poptávky z rozhovoru vymazaného i sloučeného nenesou název, ani odmítnutá nad denním stropem', function () {
    [$a] = Companies::two();
    $messages = ['from' => Rooms::sms($a, '+420777000222', 'Dobrý den.'), 'into' => Rooms::sms($a, '+420777000111', 'Dobrý den.'), 'other' => Rooms::sms($a, '+420777000333', 'Dobrý den.')];
    $outcomes = [];
    foreach ($messages as $who => $message) {
        // Čtvrtá poptávka dne je nad stropem: nic nezaloží, název ve vstupu ale nese.
        foreach (range(1, OpenEnquiry::PER_DAY + 1) as $number) {
            $outcomes[$who][] = CompanyActions::run($a, new OpenEnquiry((string) $message->senderPersonId, "Koupelna Horák {$who} {$number}", 'sms', (string) $message->roomId, 'seed'))->outcome;
        }
    }
    expect($outcomes)->toBe(array_fill_keys(array_keys($messages), [Outcome::Ok, Outcome::Ok, Outcome::Ok, Outcome::Rejected]));
    People::merge($a, (string) $messages['from']->senderPersonId, (string) $messages['into']->senderPersonId);
    $before = jobInvocations($a);

    eraseForInputs($a, (string) $messages['into']->senderPersonId);

    $titles = array_count_values(array_map(fn (array $invocation) => $invocation['input']['title'] === null ? 'redacted' : 'kept', jobInvocations($a)));
    $kept = array_filter(jobInvocations($a), fn (array $invocation) => $invocation['input']['title'] !== null);
    expect($titles)->toBe(['redacted' => 8, 'kept' => 4])
        ->and(array_unique(array_column(array_column($kept, 'input'), 'customerPersonId')))->toBe([(string) $messages['other']->senderPersonId])
        ->and(withoutPersonalFields(jobInvocations($a)))->toBe(withoutPersonalFields($before));
});
