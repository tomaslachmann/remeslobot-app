<?php

namespace App\Domain\Evals\Kinds\AccountGender;

use App\Domain\Evals\Cases\CaseFile;
use App\Domain\Evals\Cases\CaseKind;
use App\Domain\Evals\Cases\EvalCase;
use App\Domain\Evals\Cases\Shape;
use App\Domain\Evals\Kinds\Turn\World\TurnWorlds;
use App\Domain\Users\Gender\AccountGenderAsk;
use InvalidArgumentException;

/**
 * Druh `account_gender` (#992): skutečná otázka {@see AccountGenderAsk} nad jménem člena firmy
 * a přesná shoda s tím, jak se o něm česky mluví (`expect`, seznam správných možností: `female`,
 * `male`, `unknown`). Měří prompt a schéma, které běží v produkci. Tvar popisuje `evals/README.md`.
 */
final readonly class AccountGenderKind implements CaseKind
{
    public function __construct(
        private TurnWorlds $worlds,
        private AccountGenderAsk $ask,
    ) {}

    public function name(): string
    {
        return 'account_gender';
    }

    public function parse(CaseFile $file): EvalCase
    {
        $file->assertKeys(['name', 'expect']);
        $expect = Shape::strings($file->data['expect'] ?? null, 'expect');
        $answers = AccountGenderAsk::answers();
        if ($expect === [] || array_diff($expect, $answers) !== []) {
            throw new InvalidArgumentException('Případ `account_gender` potřebuje v `expect` aspoň jednu z možností: '.implode(', ', $answers).'.');
        }

        return new AccountGenderCase($file->id(), Shape::string($file->data['name'] ?? null, 'name'), $expect, $this->worlds, $this->ask);
    }
}
