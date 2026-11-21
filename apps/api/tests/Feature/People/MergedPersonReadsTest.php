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
use App\Domain\People\Actions\MergePersons;
use App\Domain\People\Person;
use App\Domain\People\PersonSearch;
use App\Support\Tenancy\CompanyContext;
use Tests\Support\BusinessRegister\CompanyDetailsApi;
use Tests\Support\Companies;
use Tests\Support\CompanyActions;
use Tests\Support\Jobs;
use Tests\Support\People;
use Tests\Support\Proposals;
use Tests\Support\Rooms;

/*
 * Šev 1 (#1113): čtecí cesty po sloučení lidí. Sloučený záznam je jen přesměrování, ne další člověk.
 *
 * | Cesta | Výsledek |
 * |---|---|
 * | hledání podle jména (`PersonSearch::byName`) | jen výsledný člověk |
 * | `person_id` sloučeného z dřívějšího výsledku nástroje (`PersonTargets`) | výsledný člověk |
 * | lidé pro přiřazení místnosti v aplikaci | bez sloučeného |
 * | kandidáti návrhu přiřazení (`RoomAssignmentMatch`) | bez sloučeného |
 * | lidé v kontextu diktování (`DictationContext`) | bez sloučeného |
 */

/**
 * @param  (Closure(string): void)|null  $before  co sloučený dostane před sloučením
 * @return array{from: string, into: string}
 */
function mergedPair(Company $company, ?Closure $before = null): array
{
    $into = People::create($company, 'Jana Horáková', '+420777000111');
    $from = People::create($company, 'Jana Horáčková', '+420777000222');
    $before?->__invoke($from);
    $merged = CompanyActions::run($company, new MergePersons($from, $into), actor: Actor::tradesman($company->id, Proposals::tradesman($company)));
    expect($merged->ok())->toBeTrue();

    return ['from' => $from, 'into' => $into];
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

    expect(array_map(fn (Person $person) => $person->id, $found))->toBe([$into]);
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
    // Otevřená zakázka sloučeného by ho dala mezi kandidáty přednostně, i bez části B, která zakázky převádí.
    ['from' => $from, 'into' => $into] = mergedPair($company, fn (string $from) => Jobs::create($company, $from, 'Rekonstrukce koupelny', 'Lipová 12, Brno'));
    $model = new FakeModel([Reply::withText('{"person":"nobody"}')]);

    app(RoomAssignmentMatch::class, ['model' => $model])->candidate($company->id, 'píše Jana o koupelně');
    [$prompt] = array_values(array_filter($model->prompts(), fn (Prompt $prompt) => $prompt->purpose === RoomAssignmentMatch::PURPOSE));
    $candidates = json_encode($prompt->messages, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE);
    [$dictated] = app(DictationContext::class)->of($company->id);

    expect($candidates)->toContain($into)->not->toContain($from)
        ->and($dictated)->toContain($into)->not->toContain($from);
});
