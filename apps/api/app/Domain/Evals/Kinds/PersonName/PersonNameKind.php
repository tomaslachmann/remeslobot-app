<?php

namespace App\Domain\Evals\Kinds\PersonName;

use App\Domain\Evals\Cases\CaseFile;
use App\Domain\Evals\Cases\CaseKind;
use App\Domain\Evals\Cases\EvalCase;
use App\Domain\Evals\Cases\Shape;
use App\Domain\Evals\Kinds\Turn\World\TurnWorlds;
use App\Domain\People\Names\NameForms;
use App\Domain\People\Names\PersonNameAsk;
use App\Domain\People\PersonKind;
use InvalidArgumentException;

/**
 * Druh `person_name`: skutečná otázka {@see PersonNameAsk} nad jedním jménem a přesná shoda
 * s tím, co se česky říká (`expect`, u každého pole seznam správných možností). Měří prompt
 * a schéma, které běží v produkci, ne jejich kopii v YAML. Tvar popisuje `evals/README.md`.
 */
final readonly class PersonNameKind implements CaseKind
{
    public function __construct(
        private TurnWorlds $worlds,
        private PersonNameAsk $ask,
    ) {}

    public function name(): string
    {
        return 'person_name';
    }

    public function parse(CaseFile $file): EvalCase
    {
        $file->assertKeys(['name', 'person_kind', 'expect']);
        $data = $file->data;
        $kind = Shape::optionalString($data['person_kind'] ?? null, 'person_kind', PersonKind::Individual->value);
        $fields = array_keys(NameForms::schemaProperties());
        $expect = Shape::map($data['expect'] ?? null, 'expect', $fields);

        if (array_diff($fields, array_keys($expect)) !== []) {
            throw new InvalidArgumentException('Případ `person_name` potřebuje v `expect` všechna pole: '.implode(', ', $fields).'.');
        }

        return new PersonNameCase(
            $file->id(),
            Shape::string($data['name'] ?? null, 'name'),
            PersonKind::tryFrom($kind) ?? throw new InvalidArgumentException("Neznámý druh člověka „{$kind}“."),
            array_map(fn (mixed $accepted) => Shape::strings($accepted, 'expect'), $expect),
            $this->worlds,
            $this->ask,
        );
    }
}
