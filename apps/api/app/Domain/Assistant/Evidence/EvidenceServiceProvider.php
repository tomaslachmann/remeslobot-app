<?php

namespace App\Domain\Assistant\Evidence;

use App\Domain\Assistant\Evidence\Cards\CardEvidence;
use Illuminate\Support\ServiceProvider;

/**
 * Druhy důkazu nabídky z pozorování (`propose_rule` s `evidence`, #1214): registr {@see EvidenceKinds} a jeho
 * moduly. Další druh (zápis poptávky #1217, kroky #433) přidá jeho ticket modulem a registrací tady.
 */
final class EvidenceServiceProvider extends ServiceProvider
{
    /** Druhy důkazu ({@see EvidenceKind}). */
    public const string EVIDENCE_KINDS = 'assistant.evidence_kinds';

    public function register(): void
    {
        $this->app->tag([CardEvidence::class], self::EVIDENCE_KINDS);
        EvidenceKinds::bind($this->app, self::EVIDENCE_KINDS);
    }
}
