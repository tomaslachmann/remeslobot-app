<?php

namespace App\Domain\SpendingCap;

use App\Domain\Assistant\Modes\Watcher\Cues\Guards\SpendingCap\SpendingCap;
use App\Domain\SpendingCap\Degradations\ChangeSentence\ChangeSentenceDegradation;
use App\Domain\SpendingCap\Degradations\ConversationSummary\ConversationSummaryDegradation;
use App\Domain\SpendingCap\Degradations\Degradation;
use App\Domain\SpendingCap\Degradations\Degradations;
use App\Domain\SpendingCap\Degradations\LiveDictation\LiveDictationDegradation;
use App\Domain\SpendingCap\Degradations\MemoryConsolidation\MemoryConsolidationDegradation;
use Illuminate\Contracts\Foundation\Application;
use Illuminate\Support\ServiceProvider;

/**
 * Co kód dělá nad stropem útraty firmy (ADR 0042, návrh §1.6, K6): degradace nad měkkým stropem
 * jako moduly v registru. Stav stropu je port {@see SpendingCap} (#1118).
 */
final class SpendingCapServiceProvider extends ServiceProvider
{
    /** Funkce, které nad stropem útraty šetří ({@see Degradation}). */
    public const string DEGRADATIONS = 'spending_cap.degradations';

    public function register(): void
    {
        $this->app->tag([LiveDictationDegradation::class, ChangeSentenceDegradation::class, ConversationSummaryDegradation::class, MemoryConsolidationDegradation::class], self::DEGRADATIONS);
        $this->app->singleton(Degradations::class, fn (Application $app) => new Degradations($app->tagged(self::DEGRADATIONS), $app->make(SpendingCap::class)));
    }
}
