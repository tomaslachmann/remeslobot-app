<?php

use App\Domain\Actions\Actor;
use App\Domain\Proposals\Proposals as DomainProposals;
use App\Domain\Proposals\ProposalStatus;
use App\Domain\Steps\Actions\RecordStep;
use App\Domain\Steps\StepKind;
use App\Domain\Steps\Steps;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Database\QueryException;
use Illuminate\Support\Str;
use Tests\Support\Companies;
use Tests\Support\People;
use Tests\Support\Proposals;

beforeEach(fn () => Proposals::registerTestModules());

it('firma A neodpoví ani nestáhne návrh firmy B: jeho ID u ní neexistuje (404)', function () {
    [$a, $b] = Companies::two();
    $questionB = Proposals::question($b, Proposals::room($b));
    $userA = Proposals::tradesman($a);

    expect(fn () => Proposals::answer($a, $userA, $questionB, ['option' => 'zítra']))->toThrow(ModelNotFoundException::class)
        ->and(fn () => app(DomainProposals::class)->withdraw(Actor::assistant($a->id), $questionB, (string) Str::uuid7()))->toThrow(ModelNotFoundException::class)
        ->and(Proposals::load($b, $questionB)->status)->toBe(ProposalStatus::Pending);
});

it('firma A nezaloží návrh do místnosti firmy B (404)', function () {
    [$a, $b] = Companies::two();
    $roomB = Proposals::room($b);

    expect(fn () => Proposals::raise($a, 'notice', ['text' => 'x'], $roomB))->toThrow(ModelNotFoundException::class)
        ->and(People::count($a, 'proposals'))->toBe(0);
});

it('odpověď zákazníkovi nejde navrhnout do místnosti jiné firmy (404)', function () {
    [$a, $b] = Companies::two();

    expect(fn () => Proposals::approval($a, Proposals::room($b), ['type' => 'customer_reply', 'input' => [
        'initiated_by' => 'reply', 'reply' => [], 'reply_to_input_id' => null,
    ]]))->toThrow(ModelNotFoundException::class)
        ->and(People::count($a, 'proposals'))->toBe(0);
});

it('firma B nevidí návrhy ani kroky firmy A', function () {
    [$a, $b] = Companies::two();
    $question = Proposals::question($a, Proposals::room($a));
    app(Steps::class)->record(Actor::system($a->id), new RecordStep(StepKind::Proposed, $question), 'step:1');

    expect(People::count($b, 'proposals'))->toBe(0)
        ->and(People::count($b, 'assistant_steps'))->toBe(0)
        ->and(People::count($a, 'proposals'))->toBe(1)
        ->and(People::count($a, 'assistant_steps'))->toBe(1);
});

it('krok deníku nejde navázat na návrh jiné firmy (složený cizí klíč)', function () {
    [$a, $b] = Companies::two();
    $questionB = Proposals::question($b, Proposals::room($b));

    expect(fn () => app(Steps::class)->record(Actor::system($a->id), new RecordStep(StepKind::Did, $questionB), 'step:x'))
        ->toThrow(QueryException::class, 'foreign key');
});

it('ID, které není UUID, je 404, ne chyba databáze', function (string $id) {
    [$a] = Companies::two();

    expect(fn () => Proposals::answer($a, Proposals::tradesman($a), $id, ['option' => 'zítra']))->toThrow(ModelNotFoundException::class)
        ->and(fn () => Proposals::raise($a, 'notice', ['text' => 'x'], $id))->toThrow(ModelNotFoundException::class);
})->with(['neni-uuid', '', '1; drop table proposals']);
