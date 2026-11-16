<?php

namespace App\Console\Commands\Dev;

use App\Domain\Rooms\RoomTimeline;
use Illuminate\Support\Sleep;
use Symfony\Component\Console\Formatter\OutputFormatter;

/**
 * Druhá půlka simulátoru zákazníka (#545): vypíše odchozí zprávy zákazníkům tak, jak je zapisuje
 * odchozí fronta (kanál, příjemce, stav, původ, text), a s `--follow` hlídá nové zprávy a změny
 * jejich stavu. Nic neposílá a nic nezapisuje; čte jen data firmy z `--company`.
 */
final class CustomerMessagesCommand extends DevCommand
{
    /** Jak často se sledování ptá fronty: odpověď Báry se ukáže do sekundy od zařazení. */
    private const int POLL_SECONDS = 1;

    protected $signature = 'dev:customer-messages
        {--company= : ID firmy}
        {--follow : Sledovat nové odchozí zprávy a změny jejich stavu (Ctrl-C ukončí)}
        {--limit=10 : Kolik posledních zpráv vypsat na začátku}
        {--seconds= : S --follow jak dlouho sledovat (sekundy); bez něj do Ctrl-C}';

    protected $description = 'Jen místně: vypíše odchozí zprávy zákazníkům tak, jak je zapisuje odchozí fronta. Nic neposílá.';

    /** @var array<string, string> stav, ve kterém se zpráva vypsala naposledy */
    private array $shown = [];

    public function handle(OutboundFeed $feed): int
    {
        if ($this->refused() || ($companyId = $this->companyId()) === null) {
            return self::FAILURE;
        }
        [$limit, $seconds] = [$this->positiveOption('limit', 10), $this->positiveOption('seconds', null)];
        if ($limit === false || $seconds === false) {
            return self::FAILURE;
        }
        $this->show($feed->latest($companyId, $limit));

        if (! $this->option('follow')) {
            if ($this->shown === []) {
                $this->line('Zatím žádná odchozí zpráva.');
            }

            return self::SUCCESS;
        }

        $until = $seconds === null ? null : now()->toImmutable()->addSeconds($seconds);
        $this->comment('Sleduju odchozí zprávy, Ctrl-C ukončí.');
        // `updated_at` zpráv je z hodin databáze (#756 A5): odkdy číst, se počítá na téže ose.
        $timeline = app(RoomTimeline::class);
        $since = $timeline->clock()->subSeconds(OutboundFeed::OVERLAP_SECONDS);

        while ($until === null || now()->lt($until)) {
            Sleep::for(self::POLL_SECONDS)->seconds();
            $checked = $timeline->clock();
            $this->show($feed->changedSince($companyId, $since));
            $since = $checked->subSeconds(OutboundFeed::OVERLAP_SECONDS);
        }

        return self::SUCCESS;
    }

    /**
     * Vypíše zprávy, které jsou nové nebo mají jiný stav, než s jakým se vypsaly.
     *
     * @param  list<array{id: string, status: string, text: string}>  $entries
     */
    private function show(array $entries): void
    {
        foreach ($entries as $entry) {
            if (($this->shown[$entry['id']] ?? null) !== $entry['status']) {
                // Text zprávy je od zákazníka nebo z šablony: značky v něm nejsou styl výpisu.
                $this->line(OutputFormatter::escape($entry['text']));
                $this->shown[$entry['id']] = $entry['status'];
            }
        }
    }
}
