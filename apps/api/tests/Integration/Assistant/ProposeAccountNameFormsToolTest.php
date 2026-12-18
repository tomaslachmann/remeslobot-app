<?php

use App\Domain\Actions\Actions;
use App\Domain\Actions\Actor;
use App\Domain\Ai\Reply;
use App\Domain\Assistant\Tools\ProposeAccountNameForms\ProposeAccountNameFormsTool;
use App\Domain\Proposals\Commands\CorrectAccountNameForms\CorrectAccountNameFormsCommand;
use App\Domain\Proposals\SettlementOutcome;
use App\Domain\Users\Actions\CorrectAccountNameForms;
use App\Models\User;
use App\Support\Tenancy\CompanyContext;
use App\Support\Tenancy\UserContext;
use Illuminate\Support\Facades\DB;
use Tests\Support\Appointments;
use Tests\Support\Assistant\ReplyTurns;
use Tests\Support\Assistant\TradesmanTurns;
use Tests\Support\Assistant\Turns;
use Tests\Support\CleanDatabase;
use Tests\Support\Companies;
use Tests\Support\Proposals;

/*
 * Tvary jména řemeslníka z rozhovoru (#1651, UC-3): Bára je navrhne nástrojem `propose_account_name_forms` a zapíše je až
 * souhlas na kartě (`correct_account_name_forms` → `CorrectAccountNameForms` za člena, který souhlasil). Tvary dodá model.
 *
 * | Situace | Výsledek |
 * |---|---|
 * | „o mně říkej Petr, ne pan Hájek“ | karta s tvary; po souhlasu má účet nové tvary, před ním staré |
 * | karta odmítnutá | tvary zůstanou |
 * | tvary neúplné nebo s řídicím znakem | karta nevznikne a model ví proč (schéma, nebo kontrola tvarů) |
 * | kartu schválí člen | změní se jeho tvary, tvary jiného člena firmy ne |
 */

uses(CleanDatabase::class);

const HAJEK_NAME_FORMS = ['short_name' => 'Hájek', 'initial' => 'H', 'genitive' => 'Hájka', 'dative' => 'Hájkovi', 'accusative' => 'Hájka', 'instrumental' => 'Hájkem'];
const PETR_NAME_FORMS = ['short_name' => 'Petr', 'initial' => 'P', 'genitive' => 'Petra', 'dative' => 'Petrovi', 'accusative' => 'Petra', 'instrumental' => 'Petrem'];

/** Tvary seřazené podle klíče, jak je vrací {@see storedNameForms()} (jsonb pořadí nezachová). */
function sortedNameForms(array $forms): array
{
    ksort($forms);

    return $forms;
}

/** @return array<string, mixed> tvary jména účtu `$userId`, jak jsou uložené */
function storedNameForms(string $userId): array
{
    return UserContext::run($userId, function () use ($userId): array {
        $user = User::query()->findOrFail($userId);

        $forms = ['short_name' => $user->short_name, 'initial' => $user->initial, ...($user->name_forms ?? [])];
        ksort($forms);

        return $forms;
    });
}

beforeEach(function () {
    TradesmanTurns::install();
    $this->scene = Appointments::scene();
    Turns::drainEvents();
    UserContext::run($this->scene->workerId, fn () => app(Actions::class)->run(Actor::user($this->scene->workerId), new CorrectAccountNameForms(HAJEK_NAME_FORMS)));
    $this->propose = function (array $input) {
        $model = TradesmanTurns::ask($this->scene, 'O mně říkej Petr, ne pan Hájek.', [Reply::withToolCall(ProposeAccountNameFormsTool::NAME, $input, id: 'call_forms'), Reply::withText('Máš to na kartě.')]);
        Turns::drainEvents();

        return ReplyTurns::results($model)[0];
    };
    $this->cards = fn (): array => CompanyContext::run($this->scene->company->id, fn () => DB::table('proposals')->whereRaw("payload->'command'->>'type' = ?", [CorrectAccountNameFormsCommand::NAME])->orderBy('created_at')->get()
        ->map(fn (object $card) => ['id' => $card->id, 'outcome' => $card->outcome, 'payload' => json_decode($card->payload, true)])->all());
    $this->answer = function (string $decision): void {
        Proposals::answer($this->scene->company, $this->scene->workerId, ($this->cards)()[0]['id'], ['decision' => $decision]);
        Turns::drainEvents();
    };
});

afterEach(fn () => Turns::repairInserts());

it('„o mně říkej Petr“: karta, po souhlasu má účet nové tvary a kolega ne', function () {
    $colleague = Companies::user();
    Companies::addMember($this->scene->company, $colleague, 'member');
    $colleagueBefore = storedNameForms($colleague->id);

    [, $error] = ($this->propose)(PETR_NAME_FORMS);
    [$card] = ($this->cards)();

    expect($error)->toBeFalse()
        ->and($card['payload']['text'])->toBe('Jméno v textech: Petr (Petra, Petrovi, Petra, Petrem)?')
        ->and($card['payload']['command'])->toEqual(['type' => CorrectAccountNameFormsCommand::NAME, 'input' => PETR_NAME_FORMS])
        ->and(storedNameForms($this->scene->workerId))->toBe(sortedNameForms(HAJEK_NAME_FORMS));

    ($this->answer)('approve');

    expect(storedNameForms($this->scene->workerId))->toBe(sortedNameForms(PETR_NAME_FORMS))
        ->and(storedNameForms($colleague->id))->toBe($colleagueBefore);
});

it('odmítnutá karta tvary nezmění', function () {
    ($this->propose)(PETR_NAME_FORMS);

    ($this->answer)('decline');

    expect(storedNameForms($this->scene->workerId))->toBe(sortedNameForms(HAJEK_NAME_FORMS))
        ->and(($this->cards)()[0]['outcome'])->toBe(SettlementOutcome::Declined->value);
});

it('neúplné tvary a řídicí znak kartu nezaloží', function (array $input) {
    [$text, $error] = ($this->propose)($input);

    expect($error)->toBeTrue()->and($text)->not->toBe('')->and(($this->cards)())->toBe([]);
})->with([
    'bez pádu' => [array_diff_key(PETR_NAME_FORMS, ['dative' => 1])],
    'prázdný pád' => [[...PETR_NAME_FORMS, 'dative' => ' ']],
    'řídicí znak' => [[...PETR_NAME_FORMS, 'genitive' => "Petra\x07"]],
]);
