<?php

namespace App\Domain\Crystallization\Transcript;

use IntlChar;

/** Finální segment přepisu diktátu s `segment_id` od providera přepisu. */
final readonly class TranscriptSegment
{
    public function __construct(public string $id, public string $text) {}

    /**
     * Je rozsah znaků `[from, to)` neprázdný, uvnitř segmentu a cituje víc než mezery?
     *
     * Kód text nečte: jediná normalizace je sloučení běhů bílých znaků do jedné mezery
     * a ořez okrajů (návrh §3.3, M1). Rozsah se počítá nad takto normalizovaným textem,
     * velikost písmen na délku vliv nemá.
     */
    public function contains(int $from, int $to): bool
    {
        $characters = $this->normalized();

        if ($from < 0 || $to <= $from || $to > count($characters)) {
            return false;
        }

        foreach (array_slice($characters, $from, $to - $from) as $character) {
            if ($character !== ' ') {
                return true;
            }
        }

        return false;
    }

    /** @return list<string> znaky textu s běhy bílých znaků sloučenými do jedné mezery, bez okrajových */
    private function normalized(): array
    {
        $characters = [];
        $pendingSpace = false;

        foreach (mb_str_split($this->text) as $character) {
            if (IntlChar::isUWhiteSpace($character)) {
                $pendingSpace = $characters !== [];

                continue;
            }

            if ($pendingSpace) {
                $characters[] = ' ';
                $pendingSpace = false;
            }

            $characters[] = $character;
        }

        return $characters;
    }
}
