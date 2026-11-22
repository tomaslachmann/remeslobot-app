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
use App\Support\Tenancy\CompanyContext;
use App\Support\Tenancy\UserContext;
use Carbon\CarbonImmutable;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use RuntimeException;
use Throwable;

/**
 * Týdenní shrnutí „Tento týden jsem se naučila“ (#286): po konci týdne firmy ({@see LearnedWeek})
 * připíše každému členovi do rozhovoru, co si Bára za týden zapamatovala a on to smí vidět, a dohody,
 * které z jejího návrhu řemeslník potvrdil ({@see LearnedAgreements}, #1222). Bez
 * modelu a jen když něco přibylo. Zákazníkovi nic: rozhovor je jen řemeslníka.
 *
 * Jedno shrnutí na člena, firmu a týden: ID záznamu je odvozené z firmy, člena a dne konce týdne,
 * takže další běh v témže týdnu nic nepřidá, ani když Bára mezitím něco zapomněla (záznam je už
 * zapsaný), a člen dvou firem dostane shrnutí v každé z nich. Selhání u jednoho člena se nahlásí
 * a ostatní členové shrnutí dostanou.
 */
final class LearnedWeekCommand extends Command
{
    protected $signature = 'memories:learned-week {--limit=500 : Nejvýš tolik firem v jedné dávce}';

    protected $description = 'Připíše řemeslníkům týdenní shrnutí toho, co se Bára naučila';

    public function handle(Conversation $conversation, LearnedWeek $week, LearnedAgreements $agreements): int
    {
        $limit = max(1, (int) $this->option('limit'));
        $now = now()->toImmutable();
        $failed = false;
        $after = null;

        do {
            /** @var list<object{company_id: string}> $companies */
            $companies = DB::select('select company_id from memories_learned_companies(?, ?, ?)', [LearnedWeek::since($now)->toIso8601ZuluString('microsecond'), $after, $limit]);
            foreach ($companies as $row) {
                $after = $row->company_id;
                try {
                    $failed = CompanyContext::run($after, fn (): bool => $this->summarize($conversation, $week, $agreements, $after, $now)) || $failed;
                } catch (Throwable $error) {
                    report($error);
                    $failed = true;
                }
            }
        } while (count($companies) === $limit);

        return $failed ? self::FAILURE : self::SUCCESS;
    }

    /**
     * Shrnutí týdne pro každého aktivního člena firmy z kontextu, kterému něco přibylo. Vrátí, jestli
     * u některého člena selhalo; selhání nahlásí a pokračuje dalším členem.
     */
    private function summarize(Conversation $conversation, LearnedWeek $week, LearnedAgreements $agreements, string $companyId, CarbonImmutable $now): bool
    {
        $due = $week->due(Company::current()->timezone, $now);
        if ($due === null) {
            return false;
        }
        $proposed = $agreements->learned($due);
        $failed = false;
        foreach (Membership::activeUserIds() as $userId) {
            try {
                // Celý člen ve vlastním `UserContext::run` (savepoint v transakci firmy): chyba SQL
                // u jednoho člena transakci nezablokuje a ostatním se shrnutí zapíše.
                UserContext::run($userId, function () use ($conversation, $week, $companyId, $userId, $due, $proposed): void {
                    $learned = $week->learned($userId, $due);
                    if ($learned !== [] || $proposed !== []) {
                        $entryId = EntryIds::derived(LearnedWeekKind::NAME.":{$companyId}:{$userId}:{$due['week']}");
                        $body = array_filter([LearnedWeekKind::MEMORY_IDS => $learned, LearnedWeekKind::RULE_VERSION_IDS => $proposed]);
                        $this->append($conversation, $companyId, new AppendEntry($entryId, $userId, LearnedWeekKind::NAME, $body));
                    }
                });
            } catch (Throwable $error) {
                report($error);
                $failed = true;
            }
        }

        return $failed;
    }

    /**
     * Zapíše shrnutí do rozhovoru člena z `UserContext`.
     *
     * @throws Rejection zápis odmítnutý jinak než tím, že shrnutí týdne už člen má
     */
    private function append(Conversation $conversation, string $companyId, AppendEntry $entry): void
    {
        try {
            $result = $conversation->append(Actor::system($companyId), $entry);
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
