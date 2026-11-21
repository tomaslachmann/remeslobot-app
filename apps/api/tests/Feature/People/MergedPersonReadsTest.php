<?php

use App\Domain\Actions\Actor;
use App\Domain\Ai\FakeModel;
use App\Domain\Ai\Prompt;
use App\Domain\Ai\Reply;
use App\Domain\Ai\ToolCall;
use App\Domain\Assistant\Tools\PersonTargets;
use App\Domain\Assistant\Tools\ProposeRoomAssignment\RoomAssignmentMatch;
use App\Domain\Company\Company;
use App\Domain\Dictation\Passes\DictationContext;
use App\Domain\Drawer\Records\RecordAddress;
use App\Domain\Drawer\Records\RecordKinds;
use App\Domain\People\Actions\MergePersons;
use App\Domain\People\Person;
use App\Domain\People\PersonSearch;
use App\Support\Tenancy\CompanyContext;
use Tests\Support\Actions\RunStatement;
use Tests\Support\Appointments;
use Tests\Support\BusinessRegister\CompanyDetailsApi;
use Tests\Support\Companies;
use Tests\Support\CompanyActions;
use Tests\Support\Jobs;
use Tests\Support\Memories;
use Tests\Support\People;
use Tests\Support\Proposals;
use Tests\Support\Rooms;

/*
 * Šev 1 (#1113): čtecí cesty po sloučení lidí. Sloučený záznam je jen přesměrování, ne další člověk.
 *
 * | Cesta | Výsledek |
 * |---|---|
 * | hledání podle jména (`PersonSearch::byName`) | jen výsledný člověk |
 * | `person_id` sloučeného z dřívějšího výsledku nástroje (`PersonTargets::of` i `certain`) | výsledný člověk |
 * | filtr `person_id` sloučeného ve výpisu zakázek, paměti a návštěv | záznamy výsledného |
 * | lidé pro přiřazení místnosti v aplikaci | bez sloučeného |
 * | kandidáti návrhu přiřazení (`RoomAssignmentMatch`) | bez sloučeného |
 * | lidé v kontextu diktování (`DictationContext`) | bez sloučeného |
 */

/** Sloučí nového člověka do `$into` a vrátí ID sloučeného. */
function mergedInto(Company $company, string $into, ?string $tradesmanId = null): string
{
    $from = People::create($company, 'Jana Horáčková', '+420777000222');
    $merged = CompanyActions::run($company, new MergePersons($from, $into), actor: Actor::tradesman($company->id, $tradesmanId ?? Proposals::tradesman($company)));
    expect($merged->ok())->toBeTrue();

    return $from;
}

/** @return array{from: string, into: string} */
function mergedPair(Company $company): array
{
    $into = People::create($company, 'Jana Horáková', '+420777000111');

    return ['from' => mergedInto($company, $into), 'into' => $into];
}

it('hledání podle jména sloučeného vynechá', function () {
    $company = Companies::create('Hájek podlahy');
    ['into' => $into] = mergedPair($company);

    $found = CompanyContext::run($company->id, fn () => app(PersonSearch::class)->byName('Jana', 10));

    expect(array_map(fn (Person $person) => $person->id, $found))->toBe([$into]);
});

it('person_id sloučeného z dřívějšího výsledku vede na výsledného člověka', function () {
    $company = Companies::create('Hájek podlahy');
    ['from' => $from, 'into' => $into] = mergedPair($company);
    $call = new ToolCall('call_1', 'visits', json_encode(['name' => 'Jana Horáčková', 'person_id' => strtoupper($from)], JSON_THROW_ON_ERROR));

    $found = CompanyContext::run($company->id, fn () => PersonTargets::of($call, 10));
    // Zápisy Báry (`name_person`, `remember`, `draft_customer_message`) berou jistého člověka: výsledného (#1113).
    [$certain, $candidates] = CompanyContext::run($company->id, fn () => PersonTargets::certain($call, 10));

    expect(array_map(fn (Person $person) => $person->id, $found))->toBe([$into])
        ->and($certain?->id)->toBe($into)
        ->and($candidates)->toBe([]);
});

it('lidé pro přiřazení místnosti v aplikaci sloučeného nenabídnou', function () {
    $owner = CompanyDetailsApi::owner($this);
    $company = Companies::find($owner['company']);
    ['from' => $from, 'into' => $into] = mergedPair($company);
    $room = Rooms::hiddenCall($company, 'call-1');

    $people = $this->withToken($owner['token'])->getJson("/api/companies/{$company->id}/rooms/{$room->roomId}/assignment/people")->assertOk()->json('people');

    expect(array_column($people, 'id'))->toContain($into)->not->toContain($from);
});

it('kandidáti návrhu přiřazení a kontext diktování sloučeného nemají', function () {
    $company = Companies::create('Hájek podlahy');
    $into = People::create($company, 'Jana Horáková', '+420777000111');
    $job = Jobs::create($company, $into, 'Rekonstrukce koupelny', 'Lipová 12, Brno');
    $from = mergedInto($company, $into);
    // Otevřená zakázka na sloučeném (souběžně založená, kvůli ní je pojistka) by ho dala mezi kandidáty přednostně.
    expect(CompanyActions::run($company, new RunStatement('update jobs set customer_person_id = ? where id = ?', [$from, $job]))->ok())->toBeTrue();
    $model = new FakeModel([Reply::withText('{"person":"nobody"}')]);

    app(RoomAssignmentMatch::class, ['model' => $model])->candidate($company->id, 'píše Jana o koupelně');
    [$prompt] = array_values(array_filter($model->prompts(), fn (Prompt $prompt) => $prompt->purpose === RoomAssignmentMatch::PURPOSE));
    $candidates = json_encode($prompt->messages, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE);
    [$dictated] = app(DictationContext::class)->of($company->id);

    expect($candidates)->toContain($into)->not->toContain($from)
        ->and($dictated)->toContain($into)->not->toContain($from);
});

it('filtr person_id sloučeného ve výpisu zakázek, paměti a návštěv vrátí záznamy výsledného', function () {
    $this->travelTo(Appointments::at('2026-09-01 10:00'));
    $scene = Appointments::scene();
    $visit = $scene->agreed(Appointments::slot('2026-09-07 08:00'));
    $memory = Memories::id(Memories::remember($scene->company, 'Zvonit dvakrát.', 'person', $scene->customerId));
    $this->travelTo(Appointments::at('2026-11-09 10:00'));
    // Záznamy jsou výsledného člověka, takže test platí s převodem záznamů sloučeného (část B) i bez něj.
    $from = mergedInto($scene->company, $scene->customerId, $scene->workerId);
    $kinds = app(RecordKinds::class);
    $listed = fn (string $kind) => CompanyContext::run($scene->company->id, fn () => array_map(
        fn (RecordAddress $address) => $address->toString(),
        $kinds->list($kinds->query($kind, ['person_id' => strtoupper($from)]), $scene->tradesman())->addresses(),
    ));

    expect($listed('jobs'))->toBe(["jobs/{$scene->jobId}"])
        ->and($listed('memories'))->toBe(["memories/{$memory}"])
        ->and($listed('visits'))->toBe(["visits/{$visit}"]);
});
