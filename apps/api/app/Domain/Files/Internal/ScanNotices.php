<?php

namespace App\Domain\Files\Internal;

use App\Domain\Actions\Actor;
use App\Domain\Files\ScanStatus;
use App\Domain\Proposals\Actions\RaiseProposal;
use App\Domain\Proposals\Informing\About;
use App\Domain\Proposals\Informing\AlwaysAlert;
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
    public function __construct(private Proposals $proposals) {}

    /**
     * @param  list<string>  $fileIds
     * @param  ScanStatus|null  $result  skrývající výsledek kontroly, nebo null = kontrolu se nepodařilo provést
     */
    public function notify(string $companyId, array $fileIds, ?ScanStatus $result, ?string $signature): void
    {
        $text = self::text($result, $signature);
        $outcome = $result === null ? 'failed' : $result->value;
        // Kontrola, která se nepovedla ani po opakování, po řemeslníkovi něco chce; výsledek kontroly jen říká, co se stalo.
        $about = $result === null ? About::always(AlwaysAlert::UnfinishedTask) : About::noArea();
        foreach ($fileIds as $fileId) {
            $result = $this->proposals->raise(Actor::system($companyId), new RaiseProposal(
                'notice', FileSubject::NAME, $fileId, ['text' => $text], "file-scan:{$fileId}:{$outcome}", about: $about,
            ));
            if (! $result->ok()) {
                throw new RuntimeException("Upozornění na kontrolu souboru nejde založit: {$result->reason}");
            }
        }
    }

    /**
     * Rozhodnutí zakladatele (#160): u viru upozornění uvádí jeho název a že jsme soubor smazali;
     * neověřitelný soubor se jen skryje („soubor nejde ověřit“, bez technického názvu limitu).
     */
    private static function text(?ScanStatus $result, ?string $signature): string
    {
        return match ($result) {
            ScanStatus::Infected => 'Soubor obsahoval virus'.($signature === null ? '' : " ({$signature})").', proto jsme ho smazali.',
            ScanStatus::Unverifiable => 'Soubor nešlo ověřit: kontrola virů ho nedokázala celý prohlédnout, proto zůstane skrytý.',
            default => 'Soubor se nepodařilo zkontrolovat na viry, proto zatím zůstává skrytý. Nahraj ho prosím znovu.',
        };
    }
}
