<?php

use App\Domain\Actions\ActionContext;
use App\Domain\Actions\Rejection;
use App\Domain\Assistant\Modes\Watcher\PersonErasure\ThinkingErasureStep;
use App\Domain\Assistant\PersonErasure\DerivedTextErasureStep;
use App\Domain\People\Actions\ErasePerson;
use App\Domain\People\Erasure\ErasureStep;
use App\Domain\People\Erasure\ErasureSteps;
use App\Domain\People\Person;
use App\Domain\Rooms\Room;
use App\Support\Tenancy\CompanyContext;
use App\Support\Tenancy\Connections;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\Support\Appointments;
use Tests\Support\CleanDatabase;
use Tests\Support\Companies;
use Tests\Support\CompanyActions;
use Tests\Support\People;

/*
 * Výmaz člověka a to, co si parťák zapsal nebo složil (#298, díl 2). Řádky zakládá test přímo pod vlastníkem schématu
 * a pod ním je i čte, mimo RLS: shrnutí a hledání patří jen svému uživateli a jinak by test viděl jen část.
 *
 * | Data | Po výmazu |
 * |---|---|
 * | rozhodnutí (`assistant_decisions`) nad místností a zakázkou člověka | smazaná |
 * | podněty (`assistant_cues`) nad místností a zakázkou člověka, i čekající a sloučené | smazané |
 * | rozhodnutí a podněty nad místností člověka, který se do něj sloučil | smazané |
 * | rozhodnutí a podněty firmy a jiného zákazníka | beze změny |
 * | shrnutí rozhovoru (`conversation_summaries`) všech členů firmy | smazaná |
 * | hledání v šuplíku (`drawer_searches`) všech členů firmy, i to, které běží | smazaná |
 * | tytéž tabulky jiné firmy | beze změny |
 * | odmítnutý výmaz | nesmaže nic |
 */
uses(CleanDatabase::class);

const THINKING_TABLES = ['assistant_decisions', 'assistant_cues', 'conversation_summaries', 'drawer_searches'];

function thinkingRows(string $table, string $companyId): array
{
    return DB::connection(Connections::OWNER)->table($table)->where('company_id', $companyId)->orderBy('id')->pluck('id')->all();
}

function roomOf(Appointments $scene, string $personId): string
{
    return (string) CompanyContext::run($scene->company->id, fn () => Room::query()->where('person_id', $personId)->value('id'));
}

function decisionOn(string $companyId, string $type, string $subjectId): string
{
    DB::connection(Connections::OWNER)->table('assistant_decisions')->insert([
        'id' => $id = (string) Str::uuid7(), 'company_id' => $companyId, 'turn_id' => (string) Str::uuid7(), 'subject_type' => $type, 'subject_id' => $subjectId,
        'kind' => 'silent', 'reason' => 'other', 'note' => 'Horáková z Lipové čeká', 'local_date' => '2026-11-09',
    ]);

    return $id;
}

function cueOn(string $companyId, string $type, string $subjectId, string $status = 'pending', ?string $mergedInto = null): string
{
    DB::connection(Connections::OWNER)->table('assistant_cues')->insert([
        'id' => $id = (string) Str::uuid7(), 'company_id' => $companyId, 'subject_type' => $type, 'subject_id' => $subjectId, 'kind' => 'event',
        'source_ref' => (string) Str::uuid7(), 'due_at' => now(), 'status' => $status, 'merged_into' => $mergedInto, 'local_date' => '2026-11-09',
        'created_at' => now(), 'updated_at' => now(),
    ]);

    return $id;
}

/** Shrnutí a dvě hledání (hotové a běžící) člena firmy. */
function derivedTextsOf(string $companyId, string $userId): void
{
    $owner = DB::connection(Connections::OWNER);
    $owner->table('conversation_summaries')->insert([
        'id' => (string) Str::uuid7(), 'company_id' => $companyId, 'user_id' => $userId, 'from_seq' => 1, 'to_seq' => 4,
        'text' => 'Horáková z Lipové 12 chce opravit kohout.', 'composed_at' => now(),
    ]);
    foreach (['done', 'searching'] as $state) {
        $owner->table('drawer_searches')->insert([
            'id' => (string) Str::uuid7(), 'company_id' => $companyId, 'user_id' => $userId, 'question' => 'Co dlužím Horákové?', 'state' => $state,
            'answer' => $state === 'done' ? json_encode(['text' => 'Horáková, Lipová 12: nic.']) : null, 'created_at' => now(), 'updated_at' => now(),
        ]);
    }
}

it('po výmazu nezbyde rozhodnutí ani podnět nad místností a zakázkou člověka, shrnutí ani hledání firmy; cizí zůstane', function () {
    $scene = Appointments::scene(phone: '731000111');
    $company = $scene->company->id;
    $other = $scene->otherCustomer();
    $merged = $scene->otherCustomer('731000222');
    $mergedRoom = roomOf($scene, $merged->customerId);
    People::merge($scene->company, $merged->customerId, $scene->customerId);
    $colleague = Companies::user();
    Companies::addMember($scene->company, $colleague, 'member');
    $foreign = Appointments::scene(phone: '602999888');
    $room = roomOf($scene, $scene->customerId);

    $kept = [];
    foreach ([['room', $room], ['job', $scene->jobId], ['room', $mergedRoom]] as [$type, $subjectId]) {
        decisionOn($company, $type, $subjectId);
        $into = cueOn($company, $type, $subjectId);
        cueOn($company, $type, $subjectId, 'merged', $into);
    }
    foreach ([['room', roomOf($scene, $other->customerId)], ['job', $other->jobId], ['company', $company]] as [$type, $subjectId]) {
        $kept['assistant_decisions'][] = decisionOn($company, $type, $subjectId);
        $kept['assistant_cues'][] = $into = cueOn($company, $type, $subjectId);
        $kept['assistant_cues'][] = cueOn($company, $type, $subjectId, 'merged', $into);
    }
    derivedTextsOf($company, $scene->workerId);
    derivedTextsOf($company, $colleague->id);
    decisionOn($foreign->company->id, 'room', roomOf($foreign, $foreign->customerId));
    cueOn($foreign->company->id, 'room', roomOf($foreign, $foreign->customerId));
    derivedTextsOf($foreign->company->id, $foreign->workerId);
    $foreignRows = array_map(fn (string $table) => thinkingRows($table, $foreign->company->id), THINKING_TABLES);
    expect(thinkingRows('assistant_decisions', $company))->toHaveCount(6)
        ->and(thinkingRows('assistant_cues', $company))->toHaveCount(12)
        ->and(thinkingRows('conversation_summaries', $company))->toHaveCount(2)
        ->and(thinkingRows('drawer_searches', $company))->toHaveCount(4);

    $result = CompanyActions::run($scene->company, new ErasePerson($scene->customerId), actor: $scene->tradesman());

    expect($result->ok())->toBeTrue($result->reason ?? '')
        ->and(thinkingRows('assistant_decisions', $company))->toEqualCanonicalizing($kept['assistant_decisions'])
        ->and(thinkingRows('assistant_cues', $company))->toEqualCanonicalizing($kept['assistant_cues'])
        ->and(thinkingRows('conversation_summaries', $company))->toBe([])
        ->and(thinkingRows('drawer_searches', $company))->toBe([])
        ->and(array_map(fn (string $table) => thinkingRows($table, $foreign->company->id), THINKING_TABLES))->toEqual($foreignRows)
        ->and($foreignRows)->each->not->toBe([]);
});

it('odmítnutý výmaz nesmaže rozhodnutí, podněty, shrnutí ani hledání', function () {
    $scene = Appointments::scene(phone: '731000111');
    $company = $scene->company->id;
    $room = roomOf($scene, $scene->customerId);
    decisionOn($company, 'room', $room);
    cueOn($company, 'room', $room);
    derivedTextsOf($company, $scene->workerId);
    $before = array_map(fn (string $table) => thinkingRows($table, $company), THINKING_TABLES);

    $refusing = new class implements ErasureStep
    {
        public function name(): string
        {
            return 'refusing';
        }

        public function erase(ActionContext $context, Person $person, array $personIds): void
        {
            throw new Rejection('erasure_refused', 'Krok výmazu odmítl.');
        }
    };
    app()->instance(ErasureSteps::class, new ErasureSteps([app(ThinkingErasureStep::class), app(DerivedTextErasureStep::class), $refusing]));

    $result = CompanyActions::run($scene->company, new ErasePerson($scene->customerId), actor: $scene->tradesman());

    expect($result->rejectionCode(''))->toBe('erasure_refused')
        ->and(array_map(fn (string $table) => thinkingRows($table, $company), THINKING_TABLES))->toEqual($before);
});
