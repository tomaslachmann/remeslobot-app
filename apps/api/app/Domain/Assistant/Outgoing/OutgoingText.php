<?php

namespace App\Domain\Assistant\Outgoing;

use App\Domain\Assistant\AssistantTurn;
use App\Domain\Assistant\ClaimChecks\ClaimCheck;
use App\Domain\Assistant\Internal\TurnJournal;
use App\Domain\Assistant\Tools\AttemptFailure;
use App\Domain\Assistant\Tools\ToolOutcome;
use App\Domain\Assistant\Tools\ToolRun;
use Closure;

/**
 * Text, který odchází člověku, po kontrole (#1737): jeden šev pro všechny kanály ({@see OutgoingChannel}). Volající
 * dá kanál, volání nástroje a návrh, nebo formální chybu, a dostane verdikt ({@see Verdict}). Počítání pokusů
 * a rozlišení nálezu a formální chyby (#1716), obnova po pádu, znění nálezu s novým čtením (#1723), kontrolní volání
 * ({@see ClaimCheck}) a převod na výsledek pro model jsou tady; kanál dává jen nastavení. Nic neposílá.
 *
 * Bere se z kontejneru až při volání (port modelu čte konfiguraci při každém získání).
 */
final readonly class OutgoingText
{
    /** Výzva za slovy kanálu ({@see OutgoingChannel::unsent()}), když text neprošel a model má další pokus. */
    public const string REWRITE = ', přepiš ji a zavolej nástroj znovu.';

    /**
     * Výzva za nálezem kontroly (#1723): opora je jen z tohoto tahu, paměť nástrojů ji nedává, takže nález nejdřív
     * vede k novému čtení a vypuštění je až druhá možnost (zakladatel 1. 12. 2026: „Ano, jako u peněz (Doporučeno)“).
     * Obecně, bez jmen nástrojů; „ji“ navazuje na slova kanálu.
     */
    public const string REREAD = 'Paměť z dřívějších tahů oporu nedává. Když ten údaj umíš zjistit nástrojem, nejdřív si ho teď přečti znovu a řiď se výsledkem; jinak to vynech (na otázku zákazníkovi tvrzení nepotřebuješ), nebo se na to zeptej řemeslníka. Pak ji přepiš a zavolej nástroj znovu.';

    public function __construct(private ClaimCheck $check, private TurnJournal $journal) {}

    /**
     * Verdikt nad návrhem volání `$run`. Formální chybu, kterou cesta zná předem, dá volající rovnou ({@see Malformed});
     * jinak návrh skládá až `$draft`, když pokusy nedošly a volání není přehrávané obnoveným tahem: takové volání
     * výsledek už má a neodešlo, znovu se neověřuje ani neposílá. `$draft` smí vrátit i výsledek cesty, který se
     * do pokusů nepočítá (pojistka, chybějící místnost).
     *
     * @param  Malformed|Closure(): (Draft|Malformed|ToolOutcome)  $draft
     */
    public function judge(OutgoingChannel $channel, ToolRun $run, Malformed|Closure $draft): Verdict
    {
        $turn = $run->turn;
        if ($draft instanceof Malformed) {
            return $this->failed($channel, $turn, AttemptFailure::Formal, $draft->retry, $draft->reason);
        }
        if ($this->spent($channel, $turn)) {
            return Verdict::spent($this->ending($channel->limits(), $channel->limits()->spent), null);
        }
        if ($this->journal->steps($turn)->hasResultUnder($run->idempotencyKey)) {
            return Verdict::fail(ToolOutcome::error($channel->unsent().self::REWRITE));
        }
        $composed = $draft();

        return match (true) {
            $composed instanceof ToolOutcome => Verdict::fail($composed),
            $composed instanceof Malformed => $this->failed($channel, $turn, AttemptFailure::Formal, $composed->retry, $composed->reason),
            default => $this->checked($channel, $turn, $composed),
        };
    }

    /**
     * Návrh nad stropem brány je nález bez kontroly. Jinak kontrola, když ji kanál pro návrh chce; výtka Báru vede
     * nejdřív k novému čtení ({@see REREAD}).
     */
    private function checked(OutgoingChannel $channel, AssistantTurn $turn, Draft $draft): Verdict
    {
        if ($draft->aboveGate) {
            return $this->failed($channel, $turn, AttemptFailure::Finding, $channel->unsent().self::REWRITE, "{$channel->unsent()}.", $draft);
        }
        $findings = $channel->checks($turn, $draft) ? $this->check->findings($turn->companyId, $channel->checkKind(), $channel->evidence($turn, $draft)) : [];
        if ($findings === []) {
            return Verdict::pass($draft);
        }
        $reason = "{$channel->unsent()}, tohle v ní nemá oporu: ".implode('; ', $findings).'.';

        return $this->failed($channel, $turn, AttemptFailure::Finding, "{$reason} ".self::REREAD, $reason, $draft);
    }

    /**
     * Neúspěch druhu `$failure`: dokud pokus zbývá, dostane Bára `$retry`. S posledním dostane větu o vyčerpaných
     * pokusech a `$reason`, bez výzvy, kterou by už nikdo neplnil. Krok tahu uloží druh.
     */
    private function failed(OutgoingChannel $channel, AssistantTurn $turn, AttemptFailure $failure, string $retry, ?string $reason, ?Draft $draft = null): Verdict
    {
        $limits = $channel->limits();
        if ($channel->tally()->count($turn, $failure) + 1 < $limits->of($failure)) {
            return Verdict::fail(ToolOutcome::error($retry)->failedAs($failure));
        }
        $fallback = $draft === null ? null : $channel->fallback($turn, $draft);

        return Verdict::spent($this->ending($limits, trim("{$limits->spent} {$reason}"))->failedAs($failure), $fallback);
    }

    /** Došly pokusy na nálezy, nebo formální? */
    private function spent(OutgoingChannel $channel, AssistantTurn $turn): bool
    {
        $tally = $channel->tally();
        $limits = $channel->limits();

        return $tally->count($turn, AttemptFailure::Finding) >= $limits->findings || $tally->count($turn, AttemptFailure::Formal) >= $limits->formal;
    }

    /** Výsledek, když pokusy došly: konec tahu, nebo chyba, po které tah jde dál. */
    private function ending(Limits $limits, string $text): ToolOutcome
    {
        return $limits->endsTurn ? ToolOutcome::endingError($text) : ToolOutcome::error($text);
    }
}
