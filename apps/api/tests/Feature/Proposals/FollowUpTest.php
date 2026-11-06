<?php

use App\Domain\Actions\Actor;
use App\Domain\Proposals\Proposals as DomainProposals;
use App\Domain\Proposals\ProposalStatus;
use Illuminate\Support\Facades\Exceptions;
use Illuminate\Support\Str;
use Tests\Support\Companies;
use Tests\Support\People;
use Tests\Support\Proposals;
use Tests\Support\Proposals\Nudge;

beforeEach(fn () => Proposals::registerTestModules());

it('když na otázku nikdo neodpoví, připomene se po 2 hodinách jednou', function () {
    [$a] = Companies::two();
    $question = Proposals::question($a, Proposals::room($a));

    $this->travel(119)->minutes();
    Proposals::followUp();
    $before = Proposals::load($a, $question)->reminded_at;

    $this->travel(1)->minutes();
    Proposals::followUp();
    $reminded = Proposals::load($a, $question);

    $this->travel(5)->hours();
    Proposals::followUp();

    expect($before)->toBeNull()
        ->and($reminded->reminded_at)->not->toBeNull()
        ->and($reminded->status)->toBe(ProposalStatus::Pending)
        ->and($reminded->follow_up_at)->toBeNull()
        ->and(People::events($a, 'proposal.reminded'))->toHaveCount(1)
        ->and(Proposals::load($a, $question)->reminded_at?->equalTo($reminded->reminded_at))->toBeTrue();
});

it('zodpovězená otázka se nepřipomíná', function () {
    [$a] = Companies::two();
    $question = Proposals::question($a, Proposals::room($a));
    Proposals::answer($a, Proposals::tradesman($a), $question, ['option' => 'zítra']);

    $this->travel(3)->hours();
    Proposals::followUp();

    expect(Proposals::load($a, $question)->reminded_at)->toBeNull()
        ->and(People::events($a, 'proposal.reminded'))->toBe([]);
});

it('když schválení leží 24 h, vznikne nabídka ho zrušit; samo se neprovede ani po týdnu', function () {
    [$a] = Companies::two();
    $approval = Proposals::approval($a, Proposals::room($a));

    $this->travel(23)->hours();
    Proposals::followUp();
    $before = Proposals::load($a, $approval)->status;

    $this->travel(1)->hours();
    Proposals::followUp();
    $offered = Proposals::load($a, $approval);

    $this->travel(7)->days();
    Proposals::followUp();
    $later = Proposals::load($a, $approval);

    expect($before)->toBe(ProposalStatus::Pending)
        ->and($offered->status)->toBe(ProposalStatus::CancelOffered)
        ->and($offered->cancel_offered_at)->not->toBeNull()
        ->and($later->status)->toBe(ProposalStatus::CancelOffered)
        ->and($later->answer)->toBeNull()
        ->and($later->settled_at)->toBeNull()
        ->and(People::events($a, 'proposal.cancel_offered'))->toHaveCount(1)
        ->and(People::events($a, 'proposal.answered'))->toBe([]);
});

it('po nabídce zrušení jde schválení dál schválit, nebo zrušení potvrdit', function () {
    [$a] = Companies::two();
    $room = Proposals::room($a);
    $user = Proposals::tradesman($a);
    $approve = Proposals::approval($a, $room);
    $cancel = Proposals::approval($a, $room);
    $this->travel(25)->hours();
    Proposals::followUp();

    $approved = Proposals::answer($a, $user, $approve, ['decision' => 'approve']);
    $withdrawn = app(DomainProposals::class)->confirmCancel(Actor::tradesman($a->id, $user), $cancel, (string) Str::uuid7());

    expect($approved->ok())->toBeTrue()
        ->and(Proposals::load($a, $approve)->status)->toBe(ProposalStatus::Answered)
        ->and($withdrawn->ok())->toBeTrue()
        ->and(Proposals::load($a, $cancel)->status)->toBe(ProposalStatus::Withdrawn);
});

it('oznámení žádný navazující krok nemá', function () {
    [$a] = Companies::two();
    $notice = Proposals::id(Proposals::raise($a, 'notice', ['text' => 'Novák zaplatil zálohu.'], Proposals::room($a)));

    $this->travel(30)->days();
    Proposals::followUp();

    expect(Proposals::load($a, $notice))->status->toBe(ProposalStatus::Pending)->reminded_at->toBeNull()->follow_up_at->toBeNull();
});

it('navazující krok proběhne v každé firmě zvlášť', function () {
    [$a, $b] = Companies::two();
    $questionA = Proposals::question($a, Proposals::room($a));
    $questionB = Proposals::question($b, Proposals::room($b));

    $this->travel(2)->hours();
    Proposals::followUp();

    expect(Proposals::load($a, $questionA)->reminded_at)->not->toBeNull()
        ->and(Proposals::load($b, $questionB)->reminded_at)->not->toBeNull()
        ->and(People::events($a, 'proposal.reminded'))->toHaveCount(1)
        ->and(People::events($b, 'proposal.reminded'))->toHaveCount(1);
});

it('rozbitý navazující krok se zapíše a odloží s rostoucím odkladem; nahlásí se jen první selhání', function () {
    Exceptions::fake();
    Nudge::$failures = 2;
    [$a] = Companies::two();
    $poll = Proposals::id(Proposals::raise($a, 'poll', ['scale' => 5], Proposals::room($a)));

    $this->travel(30)->minutes();
    Proposals::followUp();
    $first = Proposals::load($a, $poll);
    Proposals::followUp();
    $notYet = Proposals::load($a, $poll);
    $this->travel(1)->seconds();
    Proposals::followUp();
    $second = Proposals::load($a, $poll);
    $this->travel(2)->seconds();
    Proposals::followUp();
    $done = Proposals::load($a, $poll);

    expect($first)->follow_up_failures->toBe(1)->reminded_at->toBeNull()
        ->and($first->follow_up_at?->equalTo(now()->subSeconds(2)->startOfSecond()))->toBeTrue()
        ->and($notYet->follow_up_failures)->toBe(1)
        ->and($second->follow_up_failures)->toBe(2)
        ->and($second->follow_up_at?->equalTo(now()->startOfSecond()))->toBeTrue()
        ->and($done)->reminded_at->not->toBeNull()->follow_up_at->toBeNull()
        ->and(People::events($a, 'proposal.reminded'))->toHaveCount(1);
    Exceptions::assertReportedCount(1);
});
