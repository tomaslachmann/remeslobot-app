<?php

use App\Domain\Actions\Actor;
use App\Domain\Actions\Result;
use App\Domain\Company\Company;
use App\Domain\Proposals\Actions\RaiseProposal;
use App\Domain\Proposals\Informing\About;
use App\Domain\Proposals\Proposal;
use App\Domain\Proposals\Proposals as DomainProposals;
use App\Domain\Proposals\ProposalStatus;
use App\Domain\Proposals\Subjects\Room\RoomSubject;
use App\Support\Tenancy\CompanyContext;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\Support\CleanDatabase;
use Tests\Support\Companies;
use Tests\Support\Proposals;

/*
 * Nahrazení čekající otázky (#397): kam vede odkaz na nástupce a co nástupce smí nést a co převezme.
 * Nahrazení přes nástroj parťáka je v `tests/Integration/Assistant/PendingQuestionsTest.php`.
 */

uses(CleanDatabase::class);

function trySupersede(Company $company, string $question, RaiseProposal $replacement): Result
{
    return app(DomainProposals::class)->supersede(Actor::assistant($company->id), $question, $replacement);
}

/** Nahradí `$question` novou textovou otázkou; vrátí ID nástupce. */
function replaceQuestion(Company $company, string $room, string $question): string
{
    return Proposals::id(trySupersede($company, $question, Proposals::make('question', ['kind' => 'text', 'text' => 'Odvezeš starý kotel Junkers?'], $room)));
}

function questionCount(Company $company): int
{
    return CompanyContext::run($company->id, fn () => Proposal::query()->count());
}

/** @return array<string, mixed>|null */
function withdrawnTrace(Company $company, string $question): ?array
{
    $result = CompanyContext::run($company->id, fn () => DB::table('assistant_steps')->where('proposal_id', $question)->where('kind', 'discarded')->value('result'));

    return json_decode((string) $result, true);
}

it('pozdní odpověď ze staršího článku řetězu vede na poslední otázku, stopa v deníku na přímého nástupce', function () {
    $company = Companies::create('Hájek instalatérství');
    $room = Proposals::room($company);
    $tradesman = Proposals::tradesman($company);
    $first = Proposals::question($company, $room);
    $second = replaceQuestion($company, $room, $first);
    $third = replaceQuestion($company, $room, $second);

    foreach ([$first, $second] as $late) {
        $answer = Proposals::answer($company, $tradesman, $late, ['text' => 'Odvezu.']);
        expect($answer->rejectionCode(''))->toBe('already_decided')
            ->and($answer->data['successor_id'] ?? null)->toBe($third);
    }
    $latest = Proposals::load($company, $third);
    expect($latest->status)->toBe(ProposalStatus::Pending)->and($latest->answer)->toBeNull();

    Artisan::call('events:work', ['--once' => true]);
    // Předchůdce stáhl systém bez člověka (#1717 A3).
    expect(withdrawnTrace($company, $first))->toBe(['successor_id' => $second, 'withdrawn_because' => 'system'])
        ->and(withdrawnTrace($company, $second))->toBe(['successor_id' => $third, 'withdrawn_because' => 'system']);
});

it('odpověď, kterou by otázka odmítla, dostane po nahrazení taky odkaz na nástupce', function () {
    $company = Companies::create('Hájek instalatérství');
    $room = Proposals::room($company);
    $tradesman = Proposals::tradesman($company);
    $question = Proposals::question($company, $room);
    $notOffered = ['option' => 'nikdy'];
    expect(Proposals::answer($company, $tradesman, $question, $notOffered)->rejectionCode(''))->toBe('invalid_answer');

    $successor = replaceQuestion($company, $room, $question);

    $late = Proposals::answer($company, $tradesman, $question, $notOffered);
    expect($late->rejectionCode(''))->toBe('already_decided')
        ->and($late->data['successor_id'] ?? null)->toBe($successor);
});

it('druhé nahrazení téže otázky je „už vyřízeno“ s odkazem na poslední otázku a nic nezaloží', function () {
    $company = Companies::create('Hájek instalatérství');
    $room = Proposals::room($company);
    $question = Proposals::question($company, $room);
    $second = replaceQuestion($company, $room, $question);

    $again = trySupersede($company, $question, Proposals::make('question', ['kind' => 'text', 'text' => 'Ještě jednou.'], $room));
    expect($again->rejectionCode(''))->toBe('already_decided')
        ->and($again->data['successor_id'] ?? null)->toBe($second)
        ->and(questionCount($company))->toBe(2);

    $third = replaceQuestion($company, $room, $second);
    $late = trySupersede($company, $question, Proposals::make('question', ['kind' => 'text', 'text' => 'A znovu.'], $room));
    expect($late->data['successor_id'] ?? null)->toBe($third)
        ->and(questionCount($company))->toBe(3);
});

it('stažená otázka bez nástupce je „už vyřízeno“ bez odkazu', function () {
    $company = Companies::create('Hájek instalatérství');
    $question = Proposals::question($company, Proposals::room($company));
    expect(app(DomainProposals::class)->withdraw(Actor::assistant($company->id), $question, (string) Str::uuid7())->ok())->toBeTrue();

    $late = Proposals::answer($company, Proposals::tradesman($company), $question, ['text' => 'Odvezu.']);

    expect($late->rejectionCode(''))->toBe('already_decided')
        ->and($late->data)->not->toHaveKey('successor_id');
});

it('nástupce s obsahem, který nahrazovat nejde, je odmítnutý a původní otázka čeká dál', function (array $payload) {
    $company = Companies::create('Hájek instalatérství');
    $room = Proposals::room($company);
    $question = Proposals::question($company, $room);

    $result = trySupersede($company, $question, Proposals::make('question', $payload, $room));

    expect($result->rejectionCode(''))->toBe('supersede_not_allowed')
        ->and(Proposals::load($company, $question)->status)->toBe(ProposalStatus::Pending)
        ->and(questionCount($company))->toBe(1);
})->with([
    'víkendové připomínky' => [['kind' => 'weekend_reminders']],
    'poznámka zákazníka' => [['kind' => 'customer_note', 'text' => 'Poznámka']],
    'obsah, který registr nezná' => [['kind' => 'retired_content', 'text' => 'Nová informace.']],
]);

it('nástupce převezme group_key předchůdce, vlastní mu zůstane', function (?string $own, string $expected) {
    $company = Companies::create('Hájek instalatérství');
    $room = Proposals::room($company);
    $grouped = fn (?string $key) => new RaiseProposal('question', RoomSubject::NAME, $room, ['kind' => 'text', 'text' => 'Odvezeš kotel?'], (string) Str::uuid7(), groupKey: $key, about: About::card());
    $question = Proposals::id(Proposals::send($company, $grouped('boiler')));

    $successor = Proposals::id(trySupersede($company, $question, $grouped($own)));

    expect(Proposals::load($company, $successor)->group_key)->toBe($expected);
})->with([
    'bez vlastního' => [null, 'boiler'],
    's vlastním' => ['boiler-removal', 'boiler-removal'],
]);
