<?php

namespace App\Domain\Memories\Learned;

use App\Domain\Actions\Actor;
use App\Domain\Actions\Rejection;
use App\Domain\Company\Company;
use App\Domain\Company\Membership;
use App\Domain\Conversation\Actions\AppendEntry;
use App\Domain\Conversation\Conversation;
use App\Domain\Conversation\EntryIds;
use App\Domain\Conversation\Kinds\LearnedWeek\LearnedWeekKind;
use App\Domain\Rules\Activities\Activities;
use App\Domain\Scheduling\Activities\PlannedRun;
use App\Domain\Scheduling\Activities\ScheduledActivity;
use App\Support\Tenancy\CompanyContext;
use App\Support\Tenancy\UserContext;
use App\Support\Time\LocalDate;
use Carbon\CarbonImmutable;
use RuntimeException;
use Throwable;

/**
 * Týdenní shrnutí „Tento týden jsem se naučila“ (#286): po konci týdne firmy ({@see LearnedWeek})
 * připíše každému členovi do rozhovoru, co si Bára za týden zapamatovala a on to smí vidět, a dohody,
 * které z jejího návrhu řemeslník potvrdil ({@see LearnedAgreements}, #1222). Bez
 * modelu a jen když něco přibylo. Zákazníkovi nic: rozhovor je jen řemeslníka.
 *
 * Jedno shrnutí na člena, firmu a týden: ID záznamu je odvozené z firmy, člena a dne konce týdne,
 * takže opakovaný běh za týž týden nic nepřidá, ani když Bára mezitím něco zapomněla (záznam je už
 * zapsaný), a člen dvou firem dostane shrnutí v každé z nich. Selhání u jednoho člena se nahlásí
 * a ostatní členové shrnutí dostanou; týden se pak zkusí znovu. Vypnuté dohodou
 * ({@see LearnedWeekSummary}) nic nepřipíše a v plánu není.
 */
final readonly class LearnedWeekActivity implements ScheduledActivity
{
    public function __construct(private Conversation $conversation, private LearnedWeek $week, private LearnedAgreements $agreements, private Activities $activities) {}

    public function name(): string
    {
        return LearnedWeekSummary::NAME;
    }

    public function next(CarbonImmutable $now, ?LocalDate $since): ?PlannedRun
    {
        if (! $this->activities->enabled(LearnedWeekSummary::NAME)) {
            return null;
        }
        $timezone = Company::current()->timezone;

        return LearnedWeek::next($timezone, $since ?? $timezone->localDate($now), $now);
    }

    public function run(PlannedRun $run): bool
    {
        $for = $run->for;
        $companyId = CompanyContext::active();
        $week = LearnedWeek::ending(Company::current()->timezone, $for);
        $proposed = $this->agreements->learned($week);
        $done = true;
        foreach (Membership::activeUserIds() as $userId) {
            try {
                // Celý člen ve vlastním `UserContext::run` (savepoint v transakci firmy): chyba SQL
                // u jednoho člena transakci nezablokuje a ostatním se shrnutí zapíše.
                UserContext::run($userId, function () use ($companyId, $userId, $for, $week, $proposed): void {
                    $learned = $this->week->learned($userId, $week);
                    if ($learned !== [] || $proposed !== []) {
                        $entryId = EntryIds::derived(LearnedWeekKind::NAME.":{$companyId}:{$userId}:{$for}");
                        $body = array_filter([LearnedWeekKind::MEMORY_IDS => $learned, LearnedWeekKind::RULE_VERSION_IDS => $proposed]);
                        $this->append($companyId, new AppendEntry($entryId, $userId, LearnedWeekKind::NAME, $body));
                    }
                });
            } catch (Throwable $error) {
                report($error);
                $done = false;
            }
        }

        return $done;
    }

    /**
     * Zapíše shrnutí do rozhovoru člena z `UserContext`.
     *
     * @throws Rejection zápis odmítnutý jinak než tím, že shrnutí týdne už člen má
     */
    private function append(string $companyId, AppendEntry $entry): void
    {
        try {
            $result = $this->conversation->append(Actor::system($companyId), $entry);
            if (! $result->ok()) {
                throw new RuntimeException("Shrnutí týdne se nezapsalo: {$result->reason}");
            }
        } catch (Rejection $taken) {
            // Shrnutí týdne už člen má, jen se mezitím změnilo, co v něm Bára drží.
            if ($taken->reasonCode !== 'entry_id_taken') {
                throw $taken;
            }
        }
    }
}
