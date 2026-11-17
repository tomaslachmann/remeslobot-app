<?php

namespace App\Domain\SpendingCap;

use App\Domain\Ai\Spending\MonthlySpend;
use App\Domain\Ai\Spending\SpendWatch;
use App\Domain\Company\ReducedMode\ReducedModeReasons;
use App\Domain\SpendingCap\Cap\CompanySpendingCap;
use App\Domain\SpendingCap\Cap\SpendingCap;
use App\Domain\SpendingCap\Degradations\ChangeSentence\ChangeSentenceDegradation;
use App\Domain\SpendingCap\Degradations\ConversationSummary\ConversationSummaryDegradation;
use App\Domain\SpendingCap\Degradations\Degradation;
use App\Domain\SpendingCap\Degradations\Degradations;
use App\Domain\SpendingCap\Degradations\EveningBriefing\EveningBriefingDegradation;
use App\Domain\SpendingCap\Degradations\LiveDictation\LiveDictationDegradation;
use App\Domain\SpendingCap\Degradations\MemoryConsolidation\MemoryConsolidationDegradation;
use App\Domain\SpendingCap\Thresholds\Hard\HardCapThreshold;
use App\Domain\SpendingCap\Thresholds\NearHard\NearHardCapThreshold;
use App\Domain\SpendingCap\Thresholds\Soft\SoftCapThreshold;
use App\Domain\SpendingCap\Thresholds\SpendThreshold;
use App\Domain\SpendingCap\Thresholds\SpendThresholds;
use App\Domain\SpendingCap\Watch\CompanySpendWatch;
use Illuminate\Contracts\Foundation\Application;
use Illuminate\Support\ServiceProvider;

/**
 * Co kód dělá nad stropem útraty firmy (ADR 0042, návrh §1.6, K6): degradace nad měkkým stropem
 * jako moduly v registru. Stav stropu je port {@see SpendingCap} (#1118). Hranice útraty
 * ({@see SpendThreshold}) s oznámením firmě a úsporným režimem hlídá po zápisu útraty
 * {@see CompanySpendWatch} za portem {@see SpendWatch} (#1120).
 */
final class SpendingCapServiceProvider extends ServiceProvider
{
    /** Funkce, které nad stropem útraty šetří ({@see Degradation}). */
    public const string DEGRADATIONS = 'spending_cap.degradations';

    /** Hranice útraty za měsíc ({@see SpendThreshold}). */
    public const string THRESHOLDS = 'spending_cap.thresholds';

    public function register(): void
    {
        $this->app->bind(SpendingCap::class, fn (Application $app) => new CompanySpendingCap(
            $app->make(MonthlySpend::class),
            $app->make(ReducedModeReasons::class),
            $app->make(SoftCapThreshold::class),
            $app->make(HardCapThreshold::class),
        ));

        $this->app->tag([LiveDictationDegradation::class, ChangeSentenceDegradation::class, ConversationSummaryDegradation::class, MemoryConsolidationDegradation::class, EveningBriefingDegradation::class], self::DEGRADATIONS);
        $this->app->singleton(Degradations::class, fn (Application $app) => new Degradations($app->tagged(self::DEGRADATIONS), $app->make(SpendingCap::class)));

        $this->app->tag([SoftCapThreshold::class, NearHardCapThreshold::class, HardCapThreshold::class], self::THRESHOLDS);
        SpendThresholds::bind($this->app, self::THRESHOLDS);
        $this->app->bind(SpendWatch::class, CompanySpendWatch::class);
    }
}
