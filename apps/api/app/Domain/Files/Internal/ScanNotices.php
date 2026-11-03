<?php

namespace App\Domain\Files\Internal;

use App\Domain\Actions\Actor;
use App\Domain\Proposals\Actions\RaiseProposal;
use App\Domain\Proposals\Proposals;
use App\Domain\Proposals\Subjects\File\FileSubject;
use RuntimeException;

/**
 * Upozornění řemeslníka na soubor, který kontrolou virů neprošel (#160): oznámení (návrh
 * `notice`) k souboru. Klíč idempotence je odvozený ze souboru a výsledku, takže opakování
 * druhé upozornění nezaloží. Nezaložené upozornění je chyba, aby se volající zopakoval.
 */
final readonly class ScanNotices
{
    /** Výsledek „kontrolu se nepodařilo provést“ (vyčerpané pokusy). */
    public const string FAILED = 'failed';

    public function __construct(private Proposals $proposals) {}

    /**
     * @param  list<string>  $fileIds
     * @param  string  $outcome  stav kontroly (`infected`, `unverifiable`) nebo {@see self::FAILED}
     */
    public function notify(string $companyId, array $fileIds, string $outcome, ?string $signature): void
    {
        $text = self::text($outcome, $signature);
        foreach ($fileIds as $fileId) {
            $result = $this->proposals->raise(Actor::system($companyId), new RaiseProposal(
                'notice', FileSubject::NAME, $fileId, ['text' => $text], "file-scan:{$fileId}:{$outcome}",
            ));
            if (! $result->ok()) {
                throw new RuntimeException("Upozornění na kontrolu souboru nejde založit: {$result->reason}");
            }
        }
    }

    /** Rozhodnutí zakladatele (#160): upozornění uvádí název viru a že jsme soubor smazali. */
    private static function text(string $outcome, ?string $signature): string
    {
        $found = $signature === null ? '' : " ({$signature})";

        return match ($outcome) {
            'infected' => "Soubor obsahoval virus{$found}, proto jsme ho smazali.",
            'unverifiable' => "Soubor nešel celý zkontrolovat na viry{$found}, proto jsme ho smazali.",
            default => 'Soubor se nepodařilo zkontrolovat na viry, proto zatím zůstává skrytý. Nahrajte ho prosím znovu.',
        };
    }
}
