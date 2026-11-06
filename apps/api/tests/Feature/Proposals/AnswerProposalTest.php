<?php

use App\Domain\Actions\Actions;
use App\Domain\Actions\Actor;
use App\Domain\Actions\Outcome;
use App\Domain\Actions\SignatureVerifier;
use App\Domain\Company\Company;
use App\Domain\Proposals\DeviceSignature;
use App\Domain\Proposals\Proposals as DomainProposals;
use App\Domain\Proposals\ProposalStatus;
use Illuminate\Support\Str;
use Tests\Support\Companies;
use Tests\Support\People;
use Tests\Support\Proposals;
use Tests\Support\Proposals\AcceptSignatures;

beforeEach(fn () => Proposals::registerTestModules());

it('odpověď na otázku: vybraná možnost, nebo vlastní slova', function (array $answer) {
    [$a] = Companies::two();
    $question = Proposals::question($a, Proposals::room($a));
    $user = Proposals::tradesman($a);

    $result = Proposals::answer($a, $user, $question, $answer);
    $proposal = Proposals::load($a, $question);

    expect($result->outcome)->toBe(Outcome::Ok)
        ->and($proposal->status)->toBe(ProposalStatus::Answered)
        ->and($proposal->answer)->toBe($answer)
        ->and($proposal->answered_by)->toBe($user)
        ->and($proposal->follow_up_at)->toBeNull()
        ->and($proposal->version)->toBe(2)
        ->and(array_column(People::events($a, 'proposal.answered'), 'payload'))->toBe([['answered_by' => $user]]);
})->with([
    'možnost' => [['option' => 'v pátek']],
    'vlastní slova' => [['text' => 'Až po desáté, ráno vozím dceru.']],
]);

it('neplatná odpověď nic nezmění', function (string $type, array $answer) {
    [$a] = Companies::two();
    $room = Proposals::room($a);
    $proposal = match ($type) {
        'question' => Proposals::question($a, $room),
        'approval' => Proposals::approval($a, $room),
        'notice' => Proposals::id(Proposals::raise($a, 'notice', ['text' => 'Novák zaplatil.'], $room)),
    };

    $result = Proposals::answer($a, Proposals::tradesman($a), $proposal, $answer);

    expect($result->data['code'])->toBe('invalid_answer')
        ->and(Proposals::load($a, $proposal)->status)->toBe(ProposalStatus::Pending);
})->with([
    'možnost, která nebyla nabídnuta' => ['question', ['option' => 'v sobotu']],
    'prázdná slova' => ['question', ['text' => '']],
    'schválení bez rozhodnutí' => ['approval', ['decision' => 'maybe']],
    'oznámení s textem' => ['notice', ['acknowledged' => false]],
]);

it('když dva telefony odpoví na stejný návrh, první vyhraje a druhý dostane „už vyřízeno“', function () {
    [$a] = Companies::two();
    $question = Proposals::question($a, Proposals::room($a));
    $user = Proposals::tradesman($a);

    $first = Proposals::answer($a, $user, $question, ['option' => 'zítra']);
    $second = Proposals::answer($a, $user, $question, ['option' => 'v pátek']);

    expect($first->ok())->toBeTrue()
        ->and($second->outcome)->toBe(Outcome::Rejected)
        ->and($second->reason)->toBe('Už vyřízeno.')
        ->and($second->data)->toMatchArray(['code' => 'already_decided', 'status' => 'answered'])
        ->and(Proposals::load($a, $question)->answer)->toBe(['option' => 'zítra'])
        ->and(People::events($a, 'proposal.answered'))->toHaveCount(1);
});

it('stejný požadavek z telefonu se stejným klíčem vrátí uložený výsledek, ne „už vyřízeno“', function () {
    [$a] = Companies::two();
    $question = Proposals::question($a, Proposals::room($a));
    $user = Proposals::tradesman($a);
    $key = (string) Str::uuid7();

    Proposals::answer($a, $user, $question, ['option' => 'zítra'], key: $key);
    $again = Proposals::answer($a, $user, $question, ['option' => 'zítra'], key: $key);

    expect($again->ok())->toBeTrue()->and($again->replayed)->toBeTrue();
});

it('na návrh odpovídá jen řemeslník: parťák ani systém mlčení za souhlas nevydávají', function (Closure $actor, string $code) {
    [$a] = Companies::two();
    $approval = Proposals::approval($a, Proposals::room($a));

    $result = app(DomainProposals::class)->answer($actor($a), $approval, ['decision' => 'approve'], (string) Str::uuid7());

    expect($result->data['code'])->toBe($code)
        ->and(Proposals::load($a, $approval)->status)->toBe(ProposalStatus::Pending);
})->with([
    // Parťák bez uživatele stojí na straně zákazníka: třída rizika ho odmítne dřív než návrh (#212).
    'parťák' => [fn (Company $company) => Actor::assistant($company->id), 'forbidden_for_customer'],
    'parťák za uživatele' => [fn (Company $company) => Actor::assistantFor($company->id, Proposals::tradesman($company)), 'answer_by_tradesman'],
    'systém' => [fn (Company $company) => Actor::system($company->id), 'answer_by_tradesman'],
]);

it('souhlas s návrhem, který vyžaduje podpis, bez podpisu zařízení neprojde; zamítnutí ano', function () {
    [$a] = Companies::two();
    $room = Proposals::room($a);
    $user = Proposals::tradesman($a);
    $approve = Proposals::approval($a, $room, requiresSignature: true);
    $decline = Proposals::approval($a, $room, requiresSignature: true);

    expect(Proposals::answer($a, $user, $approve, ['decision' => 'approve'])->data['code'])->toBe('signature_required')
        ->and(Proposals::load($a, $approve)->status)->toBe(ProposalStatus::Pending)
        ->and(Proposals::answer($a, $user, $decline, ['decision' => 'decline'])->ok())->toBeTrue();
});

it('podpis uživatele bez registrovaného klíče zařízení neprojde', function () {
    [$a] = Companies::two();
    $approval = Proposals::approval($a, Proposals::room($a), requiresSignature: true);
    $hash = Proposals::load($a, $approval)->payload_hash;

    $result = Proposals::answer($a, Proposals::tradesman($a), $approval, ['decision' => 'approve'], new DeviceSignature($hash, 'valid'));

    expect($result->outcome)->toBe(Outcome::RejectedSignature)
        ->and(Proposals::load($a, $approval)->status)->toBe(ProposalStatus::Pending);
});

it('podepsaný souhlas se váže na otisk obsahu, který řemeslník viděl', function (Closure $hash, string $signature, Outcome $outcome, ?string $code) {
    app()->bind(SignatureVerifier::class, AcceptSignatures::class);
    app()->forgetInstance(Actions::class);
    [$a] = Companies::two();
    $approval = Proposals::approval($a, Proposals::room($a), requiresSignature: true);

    $result = Proposals::answer($a, Proposals::tradesman($a), $approval, ['decision' => 'approve'], new DeviceSignature($hash(Proposals::load($a, $approval)->payload_hash), $signature));
    $proposal = Proposals::load($a, $approval);

    expect($result->outcome)->toBe($outcome)
        ->and($result->data['code'] ?? null)->toBe($code)
        ->and($proposal->status)->toBe($code === null && $outcome === Outcome::Ok ? ProposalStatus::Answered : ProposalStatus::Pending)
        ->and($proposal->signature)->toBe($outcome === Outcome::Ok ? $signature : null);
})->with([
    'platný podpis aktuálního obsahu' => [fn (string $hash) => $hash, 'valid', Outcome::Ok, null],
    'podpis jiného obsahu' => [fn (string $hash) => str_repeat('0', 64), 'valid', Outcome::Rejected, 'payload_changed'],
    'neplatný podpis' => [fn (string $hash) => $hash, 'forged', Outcome::RejectedSignature, null],
]);

it('zařízení podepisuje kanonický JSON {company_id, proposal_id, payload_hash, answer}', function () {
    app()->bind(SignatureVerifier::class, AcceptSignatures::class);
    app()->forgetInstance(Actions::class);
    [$a] = Companies::two();
    $approval = Proposals::approval($a, Proposals::room($a), requiresSignature: true);
    $hash = Proposals::load($a, $approval)->payload_hash;

    Proposals::answer($a, Proposals::tradesman($a), $approval, ['decision' => 'approve'], new DeviceSignature($hash, 'valid'));

    expect(AcceptSignatures::$messages)->toBe([
        sprintf('{"answer":{"decision":"approve"},"company_id":"%s","payload_hash":"%s","proposal_id":"%s"}', $a->id, $hash, $approval),
    ]);
});

it('stažení: parťák stáhne čekající návrh, rozhodnutý už ne', function () {
    [$a] = Companies::two();
    $room = Proposals::room($a);
    $user = Proposals::tradesman($a);
    $pending = Proposals::question($a, $room);
    $answered = Proposals::question($a, $room);
    Proposals::answer($a, $user, $answered, ['option' => 'zítra']);
    $proposals = app(DomainProposals::class);

    $withdrawn = $proposals->withdraw(Actor::assistant($a->id), $pending, (string) Str::uuid7());
    $late = $proposals->withdraw(Actor::assistant($a->id), $answered, (string) Str::uuid7());

    expect($withdrawn->ok())->toBeTrue()
        ->and(Proposals::load($a, $pending))->status->toBe(ProposalStatus::Withdrawn)->follow_up_at->toBeNull()
        ->and($late->data['code'])->toBe('already_decided')
        ->and(Proposals::answer($a, $user, $pending, ['option' => 'zítra'])->data['code'])->toBe('already_decided');
});
