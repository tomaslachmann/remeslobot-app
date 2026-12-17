<?php

namespace App\Domain\Assistant\Tools\ProposeRule\Learning;

use App\Domain\Assistant\Evidence\Cards\CardEvidence;
use App\Domain\Assistant\Evidence\EvidenceKind;
use App\Domain\Assistant\Evidence\EvidenceKinds;
use App\Domain\Assistant\Modes\Watcher\WatcherServiceProvider;
use App\Domain\Assistant\Rejections\DisableRejectedAgreement;
use Illuminate\Support\ServiceProvider;

/**
 * Druhy důkazu nabídky z pozorování (`propose_rule` s `evidence`, #1214): registr {@see EvidenceKinds} a jeho
 * moduly. Leží u nabídky ({@see LearningOffer}), jediného čtenáře registru: jádro Assistantu na moduly registrů
 * neodkazuje (NamedRegistryModulesTest) a `AssistantServiceProvider` je u stropu délky. Další druh (zápis poptávky
 * #1217, kroky #433) přidá jeho ticket modulem a registrací tady.
 *
 * Tady je i opačný směr smyčky učení: samovypnutí dohody po zahozených krocích ({@see DisableRejectedAgreement}, #1219)
 * jako příprava složky Hlídače.
 */
final class EvidenceServiceProvider extends ServiceProvider
{
    /** Druhy důkazu ({@see EvidenceKind}). */
    public const string EVIDENCE_KINDS = 'assistant.evidence_kinds';

    public function register(): void
    {
        $this->app->tag([CardEvidence::class], self::EVIDENCE_KINDS);
        EvidenceKinds::bind($this->app, self::EVIDENCE_KINDS);
        $this->app->tag([DisableRejectedAgreement::class], WatcherServiceProvider::CUE_PREPARATIONS);
    }
}
