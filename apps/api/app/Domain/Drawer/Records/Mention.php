<?php

namespace App\Domain\Drawer\Records;

use App\Domain\People\Names\NameCase;
use App\Domain\People\Names\NameForms;

/**
 * Co záznam dosazuje do věty Báry místo zástupného místa (#845): člověk jméno, návštěva datum,
 * zakázka název, paměť svůj text. Říká to druh záznamu u každého řádku, jádro se podle druhu
 * nevětví.
 *
 * Pád kód z věty nehádá (ADR 0041): Bára ho u zástupného místa uvede a sem přijde jako hodnota.
 * Hotové tvary jsou data ({@see NameForms}); co tvar pro daný pád nemá (datum, název, člověk bez
 * tvarů), dosadí základní tvar.
 */
final readonly class Mention
{
    /**
     * @param  string  $text  základní tvar
     * @param  array<string, string>  $forms  hotové tvary podle pádu ({@see NameCase})
     */
    public function __construct(
        private string $text,
        private array $forms = [],
    ) {}

    /**
     * Jediná cesta k tomu, co se dosadí. Tvar do věty: zvolený pád, a když chybí nebo ho Bára
     * neuvedla, základní tvar.
     */
    public function in(?NameCase $case = null): string
    {
        return $case === null ? $this->text : ($this->forms[$case->value] ?? $this->text);
    }
}
