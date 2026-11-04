<?php

namespace App\Domain\Crystallization\Transcript;

use IntlChar;
use InvalidArgumentException;
use Normalizer;

/**
 * Finální segment přepisu diktátu s `segment_id` od providera přepisu.
 *
 * Text se normalizuje jednou, tady při vzniku segmentu, a to jen do Unicode NFC (složené
 * `č` je jeden znak). Bílé znaky ani velikost písmen se nemění: model dostane přesně tento
 * text a rozsah opravy se kontroluje nad ním, takže oba počítají znaky ve stejném řetězci.
 */
final readonly class TranscriptSegment
{
    public string $text;

    public function __construct(public string $id, string $text)
    {
        $normalized = Normalizer::normalize($text, Normalizer::FORM_C);

        if (! is_string($normalized)) {
            throw new InvalidArgumentException("Segment {$id} nemá platný text v UTF-8.");
        }

        $this->text = $normalized;
    }

    /**
     * Citace rozsahu `[from, to)` (kódové body jako {@see contains()}), nebo `null`, když rozsah
     * neplatí. Kód text nečte, jen vyřízne doložený úsek, aby ho parťák mohl řemeslníkovi zopakovat.
     */
    public function quote(int $from, int $to): ?string
    {
        return $this->contains($from, $to) ? mb_substr($this->text, $from, $to - $from) : null;
    }

    /**
     * Je rozsah `[from, to)` neprázdný, uvnitř textu segmentu a cituje víc než bílé znaky?
     *
     * Jednotka jsou kódové body Unicode v textu {@see self::$text} (NFC), tedy přesně v tom
     * textu, který dostal model. Kód text nečte, jen počítá znaky.
     */
    public function contains(int $from, int $to): bool
    {
        $characters = mb_str_split($this->text);

        if ($from < 0 || $to <= $from || $to > count($characters)) {
            return false;
        }

        foreach (array_slice($characters, $from, $to - $from) as $character) {
            if (! IntlChar::isUWhiteSpace($character)) {
                return true;
            }
        }

        return false;
    }
}
