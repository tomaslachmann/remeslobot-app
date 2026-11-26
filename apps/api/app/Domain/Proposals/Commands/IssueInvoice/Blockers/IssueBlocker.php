<?php

namespace App\Domain\Proposals\Commands\IssueInvoice\Blockers;

use App\Domain\Proposals\Commands\IssueInvoice\InvoiceDraftFacts;

/**
 * Důvod, který brání vystavení faktury z karty (#1160): karta ho nese jako strukturovaný seznam, mobil podle něj
 * vypne schválení (#1507) a Bára ho dostane hned při vzniku karty, aby se doptala před souhlasem. Každý modul jen
 * zopakuje kontrolu, kterou dělá vystavení (`IssueDocument`), takže kód a věta jsou tytéž; vystavení je odmítne
 * i tak. Moduly jsou v {@see IssueBlockers}, jádro karty se podle druhu nevětví.
 */
interface IssueBlocker
{
    /**
     * Důvody, které tenhle modul na konceptu najde; prázdné, když vystavení nebrání.
     *
     * @return list<array{code: string, reason: string}>
     */
    public function reasons(InvoiceDraftFacts $facts): array;
}
