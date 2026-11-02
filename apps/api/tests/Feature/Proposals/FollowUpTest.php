<?php

use App\Domain\Actions\Actor;
use App\Domain\Proposals\Proposals as DomainProposals;
use App\Domain\Proposals\ProposalStatus;
use Illuminate\Support\Str;
use Tests\Support\Firmy;
use Tests\Support\People;
use Tests\Support\Proposals;

beforeEach(fn () => Proposals::registerTestModules());

it('když na otázku nikdo neodpoví, připomene se po 2 hodinách jednou', function () {
    [$a] = Firmy::dve();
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
    [$a] = Firmy::dve();
    $question = Proposals::question($a, Proposals::room($a));
    Proposals::answer($a, Proposals::tradesman($a), $question, ['option' => 'zítra']);

    $this->travel(3)->hours();
    Proposals::followUp();

    expect(Proposals::load($a, $question)->reminded_at)->toBeNull()
        ->and(People::events($a, 'proposal.reminded'))->toBe([]);
});

it('když schválení leží 24 h, vznikne nabídka ho zrušit; samo se neprovede ani po týdnu', function () {
    [$a] = Firmy::dve();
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

it('po nabídce zrušení jde schválení dál schválit, nebo zrušení potvrdit stažením', function () {
    [$a] = Firmy::dve();
    $room = Proposals::room($a);
    $user = Proposals::tradesman($a);
    $approve = Proposals::approval($a, $room);
    $cancel = Proposals::approval($a, $room);
    $this->travel(25)->hours();
    Proposals::followUp();

    $approved = Proposals::answer($a, $user, $approve, ['decision' => 'approve']);
    $withdrawn = app(DomainProposals::class)->withdraw(Actor::tradesman($a->id, $user), $cancel, (string) Str::uuid7());

    expect($approved->ok())->toBeTrue()
        ->and(Proposals::load($a, $approve)->status)->toBe(ProposalStatus::Answered)
        ->and($withdrawn->ok())->toBeTrue()
        ->and(Proposals::load($a, $cancel)->status)->toBe(ProposalStatus::Withdrawn);
});

it('oznámení žádný navazující krok nemá', function () {
    [$a] = Firmy::dve();
    $notice = Proposals::id(Proposals::raise($a, 'notice', ['text' => 'Novák zaplatil zálohu.'], Proposals::room($a)));

    $this->travel(30)->days();
    Proposals::followUp();

    expect(Proposals::load($a, $notice))->status->toBe(ProposalStatus::Pending)->reminded_at->toBeNull()->follow_up_at->toBeNull();
});

it('navazující krok proběhne v každé firmě zvlášť', function () {
    [$a, $b] = Firmy::dve();
    $questionA = Proposals::question($a, Proposals::room($a));
    $questionB = Proposals::question($b, Proposals::room($b));

    $this->travel(2)->hours();
    Proposals::followUp();

    expect(Proposals::load($a, $questionA)->reminded_at)->not->toBeNull()
        ->and(Proposals::load($b, $questionB)->reminded_at)->not->toBeNull()
        ->and(People::events($a, 'proposal.reminded'))->toHaveCount(1)
        ->and(People::events($b, 'proposal.reminded'))->toHaveCount(1);
});
