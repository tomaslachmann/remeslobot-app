<?php

namespace App\Domain\Assistant\TradesmanActs;

use App\Domain\Actions\TradesmanInApp;
use App\Domain\Events\StoredEvent;
use App\Domain\Proposals\TradesmanDecisions;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\Config;

/**
 * Způsobil událost řemeslník svým činem právě teď? Pak je vzhůru a čeká reakci, takže ani v noci nečeká na ráno (#2480,
 * #2497). Jediné místo, které to rozhoduje pro myšlení i pro oznámení kódu. Jeho čin je úkon přímo v aplikaci
 * ({@see TradesmanInApp}) a karta, kterou sám rozhodl ({@see TradesmanDecisions::behind()}): obojí říká
 * událost, druh události se nerozlišuje. „Řemeslník“ je kterýkoli člen firmy.
 *
 * „Právě teď“ je `assistant.cues.customer_step_minutes` od činu, tatáž doba, po které `UnsentAnswerGuard` bere řemeslníka
 * jako mlčícího. Co se zdrželo déle (výpadek), počká na ráno. Čte ve firmě z kontextu.
 */
final readonly class RecentTradesmanAct
{
    public function __construct(private TradesmanDecisions $decisions) {}

    public function caused(StoredEvent $event, CarbonImmutable $now): bool
    {
        $actedAt = TradesmanInApp::of($event) !== null ? $event->occurredAt : $this->decisions->behind($event);

        return $actedAt !== null && $now->lessThan($actedAt->addMinutes(Config::integer('assistant.cues.customer_step_minutes')));
    }
}
