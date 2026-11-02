<?php

namespace App\Domain\Files\Internal;

use App\Domain\Actions\Actor;
use App\Domain\Proposals\Actions\RaiseProposal;
use App\Domain\Proposals\Proposals;

/**
 * Upozornění řemeslníka na soubor, který kontrolou neprošel: oznámení (návrh typu `notice`)
 * u každého souboru s tímto obsahem. Klíč idempotence je odvozený ze souboru a výsledku,
 * takže opakovaný job druhé upozornění nezaloží.
 */
final readonly class ScanNotices
{
    public const string SUBJECT = 'file';

    public function __construct(private Proposals $proposals) {}

    /** @param list<string> $fileIds */
    public function notify(string $companyId, array $fileIds, string $outcome, string $text): void
    {
        foreach ($fileIds as $fileId) {
            $this->proposals->raise(Actor::system($companyId), new RaiseProposal(
                'notice', self::SUBJECT, $fileId, ['text' => $text], "file-scan:{$fileId}:{$outcome}",
            ));
        }
    }
}
