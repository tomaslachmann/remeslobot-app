<?php

use App\Domain\Actions\Action;
use App\Domain\Actions\ActionContext;
use App\Domain\Actions\InvocationInput;
use App\Domain\Actions\Result;
use App\Domain\Actions\Risk\Free\Free;
use App\Domain\Company\Company;
use App\Domain\Memories\Actions\ForgetMemory;
use App\Domain\Memories\Actions\RememberMemory;
use Tests\Support\Companies;
use Tests\Support\CompanyActions;
use Tests\Support\Memories;

/*
 * Vyprázdnění vstupu záznamu příkazu (#284): úzké rozhraní modulu akcí. Sáhne jen na záznam
 * typu, který volající jmenuje, jen u vlastníka běžící akce a jen u akce se značkou
 * `ForgettableInput`.
 */

/** Zavolá `InvocationInput::clear()` uvnitř akce firmy, jak ho volá modul, kterému akce patří. */
function clearInvocationInput(Company $company, string $invocationId, string $type): Result
{
    $clear = new class($invocationId, $type) implements Action, Free
    {
        public function __construct(public string $invocationId, public string $type) {}

        public function handle(ActionContext $context): array
        {
            InvocationInput::clear($context, $this->invocationId, $this->type);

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
