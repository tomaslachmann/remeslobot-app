<?php

namespace App\Domain\Drawer\Records;

use App\Domain\People\Names\NameCase;
use App\Domain\People\Names\NameForms;

/**
 * Co záznam dosazuje do věty Báry místo zástupného místa (#845): člověk jméno, návštěva datum,
 * zakázka název. Říká to druh záznamu u každého řádku, jádro se podle druhu nevětví.
 *
 * Záznam, který je sám celá věta (paměť), do věty nedosazuje nic ({@see none()}): Bára o něm
 * mluví svými slovy, místo ve větě nemá a jde jen pod ni, takže se jeho text neopakuje.
 *
 * Pád kód z věty nehádá (ADR 0041): Bára ho u zástupného místa uvede a sem přijde jako hodnota.
 * Hotové tvary jsou data ({@see NameForms}); co tvar pro daný pád nemá (datum, název, člověk bez
 * tvarů), dosadí základní tvar.
 *
 * TODO(#948): od #946 píše Bára větu hledání celou sama a tohle nikdo nečte; smazat i s
 * {@see RecordRow::$mention}.
 */
final readonly class Mention
{
    /**
     * @param  string|null  $text  základní tvar; `null` = záznam se do věty nedosazuje
     * @param  array<string, string>  $forms  hotové tvary podle pádu ({@see NameCase})
     * @param  string|null  $full  celé pojmenování v prvním pádě, když je základní tvar zkrácený
     */
    public function __construct(
        private ?string $text,
        private array $forms = [],
        private ?string $full = null,
    ) {}

    /** Záznam, který se do věty nedosazuje: místo ve větě mít nesmí, jde jen pod ni. */
    public static function none(): self
    {
        return new self(null);
    }

    /**
     * Jediná cesta k tomu, co se dosadí. Tvar do věty: zvolený pád, a když chybí nebo ho Bára
     * neuvedla, základní tvar; `null`, když záznam do věty nedosazuje nic.
     */
    public function in(?NameCase $case = null): ?string
    {
        return $case === null ? $this->text : ($this->forms[$case->value] ?? $this->text);
    }

    /**
     * Celé pojmenování v prvním pádě, pro větu, kde by dva záznamy daly stejný tvar (dva Novákové):
     * „Jan Novák, nebo Petr Novák?“. Záznam bez delšího pojmenování dá základní tvar.
     */
    public function full(): ?string
    {
        return $this->full ?? $this->text;
    }
}
