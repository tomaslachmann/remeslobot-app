<?php

use App\Domain\Actions\Risk\RiskDecision;
use App\Domain\Actions\Risk\Verdict;
use App\Domain\Assistant\Gate\StepVerdict;

/*
 * Skládání rozhodnutí kroků brány (#345): platí přísnější rozhodnutí; krok bez názoru (`pass()`)
 * je neutrální prvek a povolení oblasti nepřidá ani neubere (review #375 S1); při stejné přísnosti
 * dvou kroků s názorem platí povolení, jen když na něm stojí oba (review #375 L1, #345 z 3. 11.:
 * samostatnost „proveď a oznam“ bez povolení ho nesmí nastavit).
 */

/** Rozhodnutí kroku s názorem. */
function opinion(Verdict $verdict, bool $granted): StepVerdict
{
    return StepVerdict::of(new RiskDecision($verdict, 'test', "Důvod {$verdict->value}.", granted: $granted));
}

/** @return array{Verdict, string|null, bool} */
function folded(StepVerdict $verdict): array
{
    return [$verdict->verdict, $verdict->reason, $verdict->granted];
}

it('krok bez názoru je neutrální prvek z obou stran: povolení neubere ani u stejné přísnosti', function (Verdict $verdict, bool $granted) {
    $other = opinion($verdict, $granted);

    expect(folded(StepVerdict::pass()->and($other)))->toBe(folded($other))
        ->and(folded($other->and(StepVerdict::pass())))->toBe(folded($other))
        ->and(folded(StepVerdict::pass()->and(StepVerdict::pass())->and($other)->and(StepVerdict::pass())))->toBe(folded($other));
})->with([
    // Samostatnost „sám“ (#58) dá „proveď“ s povolením: krok, který o povolení nic neví, ho nezahodí.
    'proveď s povolením' => [Verdict::Execute, true],
    'proveď bez povolení' => [Verdict::Execute, false],
    'proveď a oznam s povolením' => [Verdict::ExecuteAndNotify, true],
    'návrh' => [Verdict::Propose, false],
    // Odmítnutí bez názoru nepřebije z žádné strany (review #375 L1).
    'odmítnutí' => [Verdict::Reject, false],
]);

it('samotný krok bez názoru je proveď bez povolení (nejpřísnější strop provedení)', function () {
    expect(folded(StepVerdict::pass()->and(StepVerdict::pass())))->toBe([Verdict::Execute, null, false]);
});

it('stejná přísnost dvou kroků s názorem: povolení platí, jen když na něm stojí oba', function (bool $first, bool $second, bool $granted) {
    $verdict = opinion(Verdict::ExecuteAndNotify, $first)->and(opinion(Verdict::ExecuteAndNotify, $second));

    expect($verdict->verdict)->toBe(Verdict::ExecuteAndNotify)
        ->and($verdict->granted)->toBe($granted);
})->with([
    'oba s povolením' => [true, true, true],
    'krok bez povolení proti třídě rizika s povolením' => [false, true, false],
    'třída rizika s povolením proti kroku bez povolení' => [true, false, false],
    'ani jeden' => [false, false, false],
]);

it('různá přísnost: platí přísnější rozhodnutí i s jeho povolením', function () {
    $propose = opinion(Verdict::Propose, false);
    $granted = opinion(Verdict::ExecuteAndNotify, true);

    expect(folded($granted->and($propose)))->toBe(folded($propose))
        ->and(folded($propose->and($granted)))->toBe(folded($propose))
        ->and(StepVerdict::reject('Ne.')->and($granted)->rejects())->toBeTrue();
});
