<?php

namespace App\Domain\Conversation\Changes;

use App\Domain\Conversation\ConversationEntry;
use App\Domain\Conversation\Things\Things;
use App\Domain\Proposals\Proposal;
use App\Support\Time\LocalDate;
use Carbon\CarbonImmutable;

/**
 * Co se v rozhovoru změnilo (vize 5.1, zakladatel 4. 11. 2026 v #220): kolik věcí přibylo
 * ({@see Things}) a kolik otevřených návrhů firmy na řemeslníka čeká, i těch starších, a k tomu
 * seznam změn (#461): poslední věci v pořadí rozhovoru a poslední čekající návrhy, nejvýš
 * {@see ChangesSinceSeen::LISTED} a {@see ChangesSinceSeen::LISTED_WAITING}. Počty jsou vždy celé.
 *
 * Od Minule: `seenSeq` je poslední záznam, který řemeslník viděl na obrazovce, `seenOn` den firmy,
 * kdy ho viděl, a `seenAt` přesný čas (#461: věta z tahu mluví „mezitím“ či „od dvou“). Bez Minule (`seenSeq` a `seenOn` jsou `null`) jsou to věci dneška od začátku dne;
 * `started` je `false` jen při úplném startu: v rozhovoru řemeslníka není žádná věc a ve firmě
 * nečeká žádný otevřený návrh. Zprávy řemeslníka start nemění; otevřený návrh firmy ano, i když
 * na něj rozhovor neodkazuje (nový člen firmy s čekajícím návrhem úplný start nemá).
 */
final readonly class ChangesSince
{
    /**
     * @param  list<ConversationEntry>  $entries  poslední věci od Minule, od nejstarší
     * @param  list<Proposal>  $waitingProposals  poslední čekající návrhy, od nejstaršího
     * @param  array<string, int>  $waitingByType  kolik návrhů čeká podle druhu, všechny, ne jen v seznamu
     */
    public function __construct(
        public ?LocalDate $seenOn,
        public ?int $seenSeq,
        public int $things,
        public int $waiting,
        public bool $started = true,
        public array $entries = [],
        public array $waitingProposals = [],
        public ?CarbonImmutable $seenAt = null,
        public array $waitingByType = [],
    ) {}

    /**
     * Otisk změn tak, jak je řemeslník uvidí dne `$today`: věta složená nad jiným otiskem je
     * zastaralá (jiné Minule, jiná hodina Minule, nová věc, jiné čekající návrhy, jiný den, a tedy
     * jiné „od včera“). Čas Minule jen na hodinu: věta o něm mluví nejvýš hodinou a opakované
     * potvrzení Minule ve stejné hodině nemá stát další volání modelu.
     * Záznamy se nemění a `seq` roste, takže věci určí počet a poslední `seq`.
     */
    public function fingerprint(LocalDate $today): string
    {
        $last = $this->entries === [] ? null : $this->entries[array_key_last($this->entries)]->seq;

        return hash('sha256', json_encode([
            (string) $today, $this->seenSeq, $this->seenAt?->format('Y-m-d\TH'), $this->started,
            $this->things, $last, $this->waiting, array_map(fn (Proposal $proposal) => $proposal->id, $this->waitingProposals),
        ], JSON_THROW_ON_ERROR));
    }
}
