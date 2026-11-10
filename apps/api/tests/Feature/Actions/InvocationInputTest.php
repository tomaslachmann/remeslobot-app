<?php

use App\Domain\Actions\Action;
use App\Domain\Actions\ActionContext;
use App\Domain\Actions\InvocationInput;
use App\Domain\Actions\Result;
use App\Domain\Actions\Risk\Free\Free;
use App\Domain\Company\Company;
use App\Domain\Memories\Actions\ForgetMemory;
use App\Domain\Memories\Actions\RememberMemory;
use App\Domain\Proposals\Actions\RaiseProposal;
use App\Support\Tenancy\CompanyContext;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\Support\Actions\InsertRow;
use Tests\Support\Companies;
use Tests\Support\CompanyActions;
use Tests\Support\Memories;
use Tests\Support\Proposals;

/*
 * Vyprázdnění vstupu záznamu příkazu (#284): úzké rozhraní modulu akcí. Sáhne jen na záznam
 * typu, který volající jmenuje, jen u vlastníka běžící akce a jen u akce se značkou
 * `ForgettableInput`. Užší `clearRecord()` (#907) sáhne jen na jeden záznam akce se značkou
 * `ForgettableRecordInput`.
 */

/** Zavolá `InvocationInput::clear()` (s `$record` užší `clearRecord()`) uvnitř akce firmy, jak ho volá modul, kterému akce patří. */
function clearInvocationInput(Company $company, string $invocationId, string $type, bool $record = false): Result
{
    $clear = new class($invocationId, $type, $record) implements Action, Free
    {
        public function __construct(public string $invocationId, public string $type, public bool $record) {}

        public function handle(ActionContext $context): array
        {
            $this->record
                ? InvocationInput::clearRecord($context, $this->invocationId, $this->type)
                : InvocationInput::clear($context, $this->invocationId, $this->type);

            return [];
        }
    };

    return CompanyActions::run($company, $clear);
}

it('záznam jiného typu, než volající jmenuje, nechá být', function () {
    $a = Companies::create('Hájek podlahy');
    $id = Memories::id(Memories::remember($a, 'Zvonit dvakrát.'));
    $forget = Memories::forget($a, Memories::id(Memories::remember($a, 'V pátek končím ve dvě.')));

    clearInvocationInput($a, (string) $forget->invocationId, RememberMemory::class);

    expect(Memories::inputs($a, ForgetMemory::class))->toHaveCount(1)
        ->and(Memories::inputs($a, ForgetMemory::class)[0])->toHaveKey('memoryId')
        ->and(Memories::writeInput($a, $id))->toMatchArray(['text' => 'Zvonit dvakrát.']);
});

it('vstup akce bez značky ForgettableInput vyprázdnit nejde', function () {
    $a = Companies::create('Hájek podlahy');
    $forget = Memories::forget($a, Memories::id(Memories::remember($a, 'V pátek končím ve dvě.')));

    expect(fn () => clearInvocationInput($a, (string) $forget->invocationId, ForgetMemory::class))->toThrow(LogicException::class, 'ForgettableInput')
        ->and(Memories::inputs($a, ForgetMemory::class)[0])->toHaveKey('memoryId');
});

it('firma B nevyprázdní vstup příkazu firmy A', function () {
    [$a, $b] = Companies::two();
    $write = Memories::remember($a, 'Zvonit dvakrát.');

    clearInvocationInput($b, (string) $write->invocationId, RememberMemory::class);

    expect(Memories::writeInput($a, Memories::id($write)))->toMatchArray(['text' => 'Zvonit dvakrát.']);
});

it('vyprázdní odmítnuté pokusy všech druhů, provedené a rozpracované nechá a vyprázdněné podruhé nepřepisuje', function () {
    $a = Companies::create('Hájek podlahy');
    $write = Memories::remember($a, 'Zvonit dvakrát.');
    $this->travelTo('2026-12-01 08:00');
    foreach (['rejected', 'rejected_hard_limit', 'rejected_signature', 'ok', 'conflict', 'pending'] as $outcome) {
        CompanyActions::run($a, new InsertRow('action_invocations', [
            'id' => (string) Str::uuid7(), 'company_id' => $a->id, 'actor_kind' => 'system', 'command_type' => RememberMemory::class,
            'input' => json_encode(['text' => 'Heslo k alarmu.']), 'outcome' => $outcome, 'created_at' => now(), 'updated_at' => now(),
        ]));
    }
    $attempts = fn () => CompanyContext::run($a->id, fn () => DB::table('action_invocations')->where('command_type', RememberMemory::class)
        ->where('id', '!=', $write->invocationId)->orderBy('outcome')->get(['outcome', 'input', 'updated_at'])
        ->map(fn (object $row) => [$row->outcome, json_decode($row->input, true), $row->updated_at])->all());

    $this->travelTo('2026-12-02 09:00');
    clearInvocationInput($a, (string) $write->invocationId, RememberMemory::class);
    $first = $attempts();
    $this->travelTo('2026-12-03 10:00');
    clearInvocationInput($a, (string) $write->invocationId, RememberMemory::class);

    expect($first)->toBe([
        ['conflict', ['text' => 'Heslo k alarmu.'], '2026-12-01 08:00:00'],
        ['ok', ['text' => 'Heslo k alarmu.'], '2026-12-01 08:00:00'],
        ['pending', ['text' => 'Heslo k alarmu.'], '2026-12-01 08:00:00'],
        ['rejected', [], '2026-12-02 09:00:00'],
        ['rejected_hard_limit', [], '2026-12-02 09:00:00'],
        ['rejected_signature', [], '2026-12-02 09:00:00'],
    ])->and($attempts())->toBe($first);
});

it('vstup jednoho záznamu jde vyprázdnit jen u akce se značkou ForgettableRecordInput; širší značka nestačí a naopak', function () {
    $a = Companies::create('Hájek podlahy');
    $write = Memories::remember($a, 'Zvonit dvakrát.');
    $raise = Proposals::raise($a, 'notice', ['text' => 'Volal pan Novák.'], Proposals::room($a));

    expect(fn () => clearInvocationInput($a, (string) $write->invocationId, RememberMemory::class, record: true))->toThrow(LogicException::class, 'ForgettableRecordInput')
        ->and(fn () => clearInvocationInput($a, (string) $raise->invocationId, RaiseProposal::class))->toThrow(LogicException::class, 'ForgettableInput')
        ->and(Memories::writeInput($a, Memories::id($write)))->toMatchArray(['text' => 'Zvonit dvakrát.'])
        ->and(Memories::inputs($a, RaiseProposal::class)[0])->toHaveKey('payload');
});

it('užší vyprázdnění sáhne jen na jmenovaný záznam, firma B na záznam firmy A nedosáhne', function () {
    [$a, $b] = Companies::two();
    $first = Proposals::raise($a, 'notice', ['text' => 'Volal pan Novák.'], Proposals::room($a));
    Proposals::raise($a, 'notice', ['text' => 'Volala paní Dvořáková.'], Proposals::room($a, '+420602111222'));

    clearInvocationInput($b, (string) $first->invocationId, RaiseProposal::class, record: true);
    $untouched = Memories::inputs($a, RaiseProposal::class);
    clearInvocationInput($a, (string) $first->invocationId, RaiseProposal::class, record: true);

    expect(array_map(fn (array $input) => $input['payload']['text'] ?? null, $untouched))->toBe(['Volal pan Novák.', 'Volala paní Dvořáková.'])
        ->and(array_map(fn (array $input) => $input['payload']['text'] ?? null, Memories::inputs($a, RaiseProposal::class)))->toBe([null, 'Volala paní Dvořáková.']);
});
