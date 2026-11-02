<?php

use App\Domain\Proposals\FollowUps\FollowUps;
use App\Domain\Proposals\FollowUps\Reminder\RemindOnce;
use App\Domain\Proposals\ProposalStatus;
use App\Domain\Proposals\SettlementOutcome;
use App\Domain\Proposals\Types\Notice\NoticeType;
use App\Domain\Proposals\Types\ProposalTypes;
use App\Domain\Steps\StepKind;
use Illuminate\Support\Facades\DB;
use Tests\Support\Firmy;
use Tests\Support\People;
use Tests\Support\Proposals;

beforeEach(fn () => Proposals::registerTestModules());

it('druh návrhu registrovaný jen v testu projde vznikem, odpovědí i navazujícím krokem beze změny jádra', function () {
    [$a] = Firmy::dve();
    $poll = Proposals::id(Proposals::raise($a, 'poll', ['scale' => '1-5'], Proposals::room($a)));

    $this->travel(30)->minutes();
    Proposals::followUp();
    $nudged = Proposals::load($a, $poll);
    $invalid = Proposals::answer($a, Proposals::tradesman($a), $poll, ['score' => 9]);
    $answered = Proposals::answer($a, Proposals::tradesman($a), $poll, ['score' => 4]);

    expect($nudged->follow_up)->toBe('nudge')
        ->and($nudged->reminded_at)->not->toBeNull()
        ->and($invalid->data['code'])->toBe('invalid_answer')
        ->and($answered->ok())->toBeTrue()
        ->and(Proposals::load($a, $poll))->status->toBe(ProposalStatus::Answered)->answer->toBe(['score' => 4])
        ->and(array_column(People::events($a, 'proposal.'), 'type'))->toBe(['proposal.raised', 'proposal.reminded', 'proposal.answered']);
});

it('registr odmítne dva moduly se stejným jménem', function () {
    expect(fn () => new ProposalTypes([new NoticeType, new NoticeType]))->toThrow(LogicException::class, 'Druh návrhu notice je registrovaný dvakrát')
        ->and(fn () => new FollowUps([new RemindOnce, new RemindOnce]))->toThrow(LogicException::class, 'Navazující krok remind_once je registrovaný dvakrát');
});

it('registr odmítne pod svým tagem třídu, která není jeho modul', function () {
    expect(fn () => new FollowUps([new NoticeType]))->toThrow(LogicException::class, 'neimplementuje');
});

it('stavy návrhu a druhy kroku v kódu a CHECK v databázi se shodují', function (string $constraint, array $values) {
    $check = (string) DB::scalar('select pg_get_constraintdef(oid) from pg_constraint where conname = ?', [$constraint]);
    preg_match_all("/'([^']+)'/", $check, $inDatabase);

    expect($inDatabase[1])->toEqualCanonicalizing($values);
})->with([
    'stav návrhu' => fn () => ['proposals_status_check', array_column(ProposalStatus::cases(), 'value')],
    'výsledek návrhu' => fn () => ['proposals_outcome_check', array_column(SettlementOutcome::cases(), 'value')],
    'druh kroku' => fn () => ['assistant_steps_kind_check', array_column(StepKind::cases(), 'value')],
]);
