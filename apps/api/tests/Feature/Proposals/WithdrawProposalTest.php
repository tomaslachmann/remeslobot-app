<?php

use App\Domain\Actions\Actor;
use App\Domain\Proposals\Proposals as DomainProposals;
use App\Domain\Proposals\ProposalStatus;
use Illuminate\Support\Str;
use Tests\Support\Companies;
use Tests\Support\Proposals;

beforeEach(fn () => Proposals::registerTestModules());

it('čekající návrh stáhne jen parťák, nabídnuté zrušení potvrdí jen řemeslník', function () {
    [$a] = Companies::two();
    $room = Proposals::room($a);
    $user = Proposals::tradesman($a);
    $offered = Proposals::approval($a, $room);
    $this->travel(25)->hours();
    Proposals::followUp();
    $pending = Proposals::approval($a, $room);
    $proposals = app(DomainProposals::class);
    $tradesman = Actor::tradesman($a->id, $user);
    $assistant = Actor::assistant($a->id);

    $refused = [
        'řemeslník stahuje čekající' => $proposals->withdraw($tradesman, $pending, (string) Str::uuid7()),
        'řemeslník potvrzuje zrušení čekajícího' => $proposals->confirmCancel($tradesman, $pending, (string) Str::uuid7()),
        'parťák stahuje nabídnuté zrušení' => $proposals->withdraw($assistant, $offered, (string) Str::uuid7()),
        'parťák za uživatele potvrzuje zrušení' => $proposals->confirmCancel(Actor::assistantFor($a->id, $user), $offered, (string) Str::uuid7()),
        'systém stahuje čekající' => $proposals->withdraw(Actor::system($a->id), $pending, (string) Str::uuid7()),
    ];

    expect(array_map(fn ($result) => $result->data['code'] ?? null, $refused))->each->toBe('withdraw_not_allowed')
        // Parťák v rozhovoru se zákazníkem zrušení nepotvrdí vůbec: třída rizika (#212).
        ->and($proposals->confirmCancel($assistant, $offered, (string) Str::uuid7())->data['code'] ?? null)->toBe('forbidden_for_customer')
        ->and(Proposals::load($a, $pending)->status)->toBe(ProposalStatus::Pending)
        ->and(Proposals::load($a, $offered)->status)->toBe(ProposalStatus::CancelOffered)
        ->and($proposals->withdraw($assistant, $pending, (string) Str::uuid7())->ok())->toBeTrue()
        ->and($proposals->confirmCancel($tradesman, $offered, (string) Str::uuid7())->ok())->toBeTrue()
        ->and(Proposals::load($a, $pending)->status)->toBe(ProposalStatus::Withdrawn)
        ->and(Proposals::load($a, $offered)->status)->toBe(ProposalStatus::Withdrawn);
});

it('rozhodnutý návrh nejde stáhnout ani zrušit: „už vyřízeno“', function () {
    [$a] = Companies::two();
    $user = Proposals::tradesman($a);
    $approval = Proposals::approval($a, Proposals::room($a));
    Proposals::answer($a, $user, $approval, ['decision' => 'approve']);
    $proposals = app(DomainProposals::class);

    expect($proposals->withdraw(Actor::assistant($a->id), $approval, (string) Str::uuid7())->data['code'])->toBe('already_decided')
        ->and($proposals->confirmCancel(Actor::tradesman($a->id, $user), $approval, (string) Str::uuid7())->data['code'])->toBe('already_decided');
});
