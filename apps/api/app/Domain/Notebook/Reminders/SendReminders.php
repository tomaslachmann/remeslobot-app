<?php

namespace App\Domain\Notebook\Reminders;

use App\Domain\Actions\Actions;
use App\Domain\Actions\Actor;
use App\Domain\Notebook\Actions\FireNotebookReminder;
use App\Domain\Notebook\NotebookEntry;
use App\Domain\Proposals\Informing\About;
use App\Domain\Proposals\Informing\AlwaysAlert;
use App\Domain\Proposals\Subjects\Notebook\NotebookEntrySubject;
use App\Domain\Proposals\Types\Notice\NoticeOnce;
use App\Support\Tenancy\CompanyContext;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * Pošle připomínky Zápisníku, na které přišla řada (#300), napříč firmami; plánovač ho pouští každou minutu (`notebook:reminders` v `routes/console.php`). Splatné
 * záznamy najde úzká funkce `notebook_reminders_due`. Řemeslník dostane oznámení (návrh `notice` nad záznamem; push
 * z něj dělá stávající tok oznámení řemeslníkovi) a pak se čas záznamu posune akcí {@see FireNotebookReminder}.
 * Oznámení jde první a pod klíčem z času připomínky, takže po pádu mezi oběma kroky se příště jen posune čas,
 * nic se neodešle dvakrát. Selhání jednoho záznamu nahlásí a pokračuje dalším. Čas připomínky tiché hodiny nedrží:
 * je to řemeslníkova vlastní věc, ne zpráva zákazníkovi.
 */
final readonly class SendReminders
{
    /** Věta oznámení; `%s` je text záznamu tak, jak ho řemeslník řekl. Vzniká bez volání modelu. */
    public const string TEXT = 'Připomínka: %s';

    public function __construct(private Actions $actions, private NoticeOnce $notices) {}

    /** @return array{sent: int, due: int} kolik záznamů se posunulo z kolika splatných */
    public function run(int $limit): array
    {
        /** @var list<object{company_id: string, id: string, remind_at: string}> $due */
        $due = DB::select('select company_id, id, remind_at from notebook_reminders_due(?, ?)', [now(), $limit]);
        $sent = 0;

        foreach ($due as $row) {
            [$companyId, $entryId] = [(string) $row->company_id, (string) $row->id];
            $dueAt = CarbonImmutable::parse((string) $row->remind_at);
            $key = "notebook:{$entryId}:reminder:{$dueAt->getTimestamp()}";

            try {
                $this->notices->raise($companyId, NotebookEntrySubject::NAME, $entryId, $key, About::always(AlwaysAlert::AskedFor), fn () => $this->text($companyId, $entryId));
                $result = $this->actions->run(Actor::system($companyId), new FireNotebookReminder($entryId, $dueAt), "notebook:{$entryId}:fire:{$dueAt->getTimestamp()}");
                $sent += $result->ok() && ($result->data['advanced'] ?? false) === true ? 1 : 0;
            } catch (Throwable $e) {
                report($e);
            }
        }

        return ['sent' => $sent, 'due' => count($due)];
    }

    /**
     * Věta oznámení z textu záznamu; `null` = nic se nepošle: záznam zmizel, mezitím není otevřený, nebo má
     * pravidlo opakování, které nejde přečíst (zaloguje se; akce posunu pak čas vymaže).
     */
    private function text(string $companyId, string $entryId): ?string
    {
        $entry = CompanyContext::run($companyId, fn () => NotebookEntry::query()->whereKey($entryId)->where('state', NotebookEntry::OPEN)->first());
        if ($entry === null) {
            return null;
        }
        if ($entry->recurrence !== null && Recurrence::fromArray($entry->recurrence) === null) {
            Log::warning('Připomínka Zápisníku má nečitelné pravidlo opakování, nic se neposílá.', ['company_id' => $companyId, 'entry_id' => $entryId]);

            return null;
        }

        return sprintf(self::TEXT, $entry->text);
    }
}
