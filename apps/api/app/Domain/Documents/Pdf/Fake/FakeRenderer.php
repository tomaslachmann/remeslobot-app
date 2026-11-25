<?php

namespace App\Domain\Documents\Pdf\Fake;

use App\Domain\Documents\Pdf\PdfRenderer;
use App\Domain\Documents\Pdf\PdfSource;
use App\Domain\Documents\Pdf\RenderFailed;

/**
 * Render pro testy a lokální vývoj bez Typstu: místo PDF vrátí bajty odvozené ze zdroje, takže
 * stejný zdroj dá stejný výsledek a jiný zdroj jiný. Zdroje si pamatuje ({@see self::$rendered})
 * a selhání jde nasimulovat ({@see self::$fails}). Mimo testy a lokální vývoj ho nejde zvolit.
 */
final class FakeRenderer implements PdfRenderer
{
    /** @var list<PdfSource> */
    public array $rendered = [];

    public bool $fails = false;

    public function name(): string
    {
        return 'fake';
    }

    public function version(): string
    {
        return 'fake';
    }

    public function render(PdfSource $source): string
    {
        if ($this->fails) {
            throw new RenderFailed('Render PDF selhal (fake).');
        }
        $this->rendered[] = $source;

        return "%PDF-fake\n".hash('sha256', serialize([$source->template, $source->data, $source->attachments, $source->createdAt->getTimestamp()]));
    }
}
