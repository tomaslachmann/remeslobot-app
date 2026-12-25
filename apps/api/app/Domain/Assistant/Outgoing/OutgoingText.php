<?php

namespace App\Domain\Assistant\Outgoing;

use App\Domain\Assistant\AssistantTurn;
use App\Domain\Assistant\ClaimChecks\CheckVerdict;
use App\Domain\Assistant\ClaimChecks\ClaimCheck;
use App\Domain\Assistant\Internal\TurnJournal;
use App\Domain\Assistant\Internal\TurnRestore;
use App\Domain\Assistant\Tools\AttemptFailure;
use App\Domain\Assistant\Tools\ToolOutcome;
use App\Domain\Assistant\Tools\ToolRun;
use App\Domain\Assistant\TurnEnd;
use Closure;

/**
 * Text, který odchází člověku, po kontrole (#1737): jeden šev pro všechny kanály ({@see OutgoingChannel}). Volající
 * dá kanál, volání nástroje a návrh, nebo formální chybu, a dostane verdikt ({@see Verdict}). Počítání pokusů
 * a rozlišení nálezu a formální chyby (#1716), obnova po pádu, znění nálezu s novým čtením (#1723), kontrolní volání
 * ({@see ClaimCheck}) a převod na výsledek pro model jsou tady; kanál dává jen nastavení a slova. Nic neposílá.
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

    /**
     * Výtka za zástupné místo, které v hotovém textu nástroje zůstalo nevyplněné ({@see TextPlace::unfilled()}): `%1$s`
     * jsou slova kanálu ({@see OutgoingChannel::unsent()}), `%2$s` místo. Jak se co píše, má každý nástroj ve svém popisu
     * (čas slovy, přes `{time:1}`, částka přes `{total:n}`), proto to věta neradí. TODO(#746): nový text pro model bez evalu.
     */
    public const string UNFILLED = '%1$s: v textu zůstalo místo %2$s, které tenhle nástroj nevyplňuje, a člověk by ho dostal doslova. Napiš text bez něj, podle popisu nástroje, a zavolej nástroj znovu.';

    /** Důvod za větou o vyčerpaných pokusech k {@see self::UNFILLED}. */
    public const string UNFILLED_REASON = '%1$s: v textu zůstalo nevyplněné místo %2$s.';

    public function __construct(private ClaimCheck $check, private TurnJournal $journal, private TurnRestore $restore) {}

    /**
     * Verdikt nad návrhem volání `$at`, nebo textu na konci tahu `$at` (#1717: odpověď v rozhovoru není volání nástroje,
     * {@see beforeCall()} se u ní nepouští; verdikt převede {@see TurnEndVerdict}). Formální chybu, kterou cesta zná předem, dá volající rovnou ({@see Malformed});
     * jinak návrh skládá až `$draft`. Obojí jen tehdy, když pokusy nedošly a volání není přehrávané obnoveným tahem:
     * takové volání výsledek už má, mezi neúspěchy je započítané a neodešlo, znovu se neověřuje, nepočítá ani neposílá
     * ({@see OutgoingChannel::replayed()}). `$draft` smí vrátit i výsledek cesty (pojistka, dohoda, chybějící místnost
     * nebo příjemce) beze změny: do pokusů se nepočítá jen s druhem {@see AttemptFailure::Refusal}, který mu dá cesta tam,
     * kde odmítnutí vzniká (#2051); chyba bez druhu je nález ({@see AttemptFailure::of()}).
     *
     * @param  Malformed|Closure(): (Draft|Malformed|ToolOutcome)  $draft
     */
    public function judge(OutgoingChannel $channel, ToolRun|TurnEnd $at, Malformed|Closure $draft): Verdict
    {
        $turn = $at->turn;
        $refused = $at instanceof ToolRun ? $this->beforeCall($channel, $at) : null;
        if ($refused !== null) {
            return $refused;
        }
        $composed = $draft instanceof Malformed ? $draft : $draft();
        if ($composed instanceof ToolOutcome) {
            return Verdict::fail($composed);
        }

        $composed = $composed instanceof Draft && $at instanceof ToolRun ? $this->filled($channel, $composed) : $composed;

        return $composed instanceof Malformed
            ? $this->failed($channel, $turn, AttemptFailure::Formal, $composed)
            : $this->checked($channel, $turn, $composed);
    }

    /**
     * Hotový text nástroje nesmí nést nevyplněné zástupné místo (`{time:1}`, `{claim:2}`): člověk by ho dostal doslova,
     * hned i z karty. Jedna definice pro všechny cesty nástrojů; je to formální chyba, ke kontrole nejde. Text na konci
     * tahu kontrakt míst nemá a návrh nad stropem brány je nedoplněný záměrně a neodejde ({@see checked()}).
     */
    private function filled(OutgoingChannel $channel, Draft $draft): Draft|Malformed
    {
        $place = $draft->aboveGate ? null : TextPlace::unfilled($draft->text);

        return $place === null ? $draft : new Malformed(sprintf(self::UNFILLED, $channel->unsent(), $place), sprintf(self::UNFILLED_REASON, $channel->unsent(), $place));
    }

    /**
     * Volání nástroje, které se neposuzuje: pokusy už došly, nebo ho obnovený tah přehrává. Text na konci tahu
     * ({@see TurnEnd}) tohle nemá: přehrané volání nemá a vyčerpané pokusy se u něj poznají až po nálezu, takže
     * odpověď, která kontrolou projde, odejde i po vrácených odpovědích z jiného důvodu (jako před #1717).
     */
    private function beforeCall(OutgoingChannel $channel, ToolRun $run): ?Verdict
    {
        if ($this->spent($channel, $run->turn)) {
            return Verdict::spent($this->ending($channel->limits(), $channel->limits()->spent), null);
        }

        return $this->journal->steps($run->turn)->hasResultUnder($run->idempotencyKey) ? Verdict::fail(ToolOutcome::error($channel->replayed())) : null;
    }

    /**
     * Návrh nad stropem brány je nález bez kontroly. Jinak kontrola, když ji kanál pro návrh chce; slova nálezu dává
     * kanál ({@see OutgoingChannel::finding()}). Na co se kanál ptá navíc ({@see AsksCheck}), odpoví totéž volání.
     *
     * Nález ověří nezávislé opakování téže kontroly nad týmž vstupem (#2381, zakladatel 24. 12. 2026: „je to v podstate
     * kontrola proti spatne kontrole“, „pro vse“). Rozhoduje jeho verdikt celý, nálezy i odpovědi: bez nálezu text projde,
     * s nálezem neprošel a do pokusů se počítá jednou. Text bez nálezu se podruhé neověřuje a opakování je nejvýš jedno.
     */
    private function checked(OutgoingChannel $channel, AssistantTurn $turn, Draft $draft): Verdict
    {
        if ($draft->aboveGate) {
            // Bez návrhu: text nad stropem brány má zástupná místa nedoplněná a do zálohy kanálu nesmí.
            return $this->failed($channel, $turn, AttemptFailure::Finding, new Malformed(self::rewrite($channel->unsent()), "{$channel->unsent()}."));
        }
        $restored = $this->restore->turn($turn);
        if (! $channel->checks($restored, $draft)) {
            return Verdict::pass($draft);
        }
        $evidence = $channel->evidence($restored, $draft);
        $questions = $channel instanceof AsksCheck ? $channel->questions() : [];
        $check = fn (): CheckVerdict => $this->check->verdict($turn->companyId, $channel->checkKind(), $evidence, $questions);
        $verdict = $check();
        if ($verdict->findings !== []) {
            $verdict = $check();
        }

        return $verdict->findings === []
            ? Verdict::pass($draft, $verdict->answers)
            : $this->failed($channel, $turn, AttemptFailure::Finding, $channel->finding(implode('; ', $verdict->findings)), $draft, $verdict);
    }

    /**
     * Nález kontroly v tvaru zákaznických kanálů (#1723): důvod slovy kanálu `$unsent` a výzva k novému čtení
     * ({@see REREAD}); po posledním pokusu jen důvod.
     */
    public static function reread(string $unsent, string $listed): Malformed
    {
        $reason = "{$unsent}, tohle v ní nemá oporu: {$listed}.";

        return new Malformed("{$reason} ".self::REREAD, $reason);
    }

    /** Přehrané volání v tvaru zákaznických kanálů: slova kanálu `$unsent` a výzva k novému pokusu. */
    public static function rewrite(string $unsent): string
    {
        return $unsent.self::REWRITE;
    }

    /**
     * Neúspěch druhu `$failure`: dokud pokus zbývá, dostane Bára výtku `$failed->retry` (i s tím, jestli vrací jen
     * jmenovaná tvrzení). S posledním dostane větu o vyčerpaných pokusech a `$failed->reason`, bez výzvy, kterou by už
     * nikdo neplnil; záloha kanálu k návrhu `$draft` jde do verdiktu i s tím, co kontrola našla (`$found`). Krok tahu uloží druh.
     */
    private function failed(OutgoingChannel $channel, AssistantTurn $turn, AttemptFailure $failure, Malformed $failed, ?Draft $draft = null, ?CheckVerdict $found = null): Verdict
    {
        $limits = $channel->limits();
        if ($channel->tally()->count($turn, $failure) + 1 < $limits->of($failure)) {
            return Verdict::fail(ToolOutcome::error($failed->retry)->failedAs($failure), $failed->namedOnly);
        }
        $fallback = $draft === null ? null : $channel->fallback($turn, $draft);

        return Verdict::spent($this->ending($limits, trim("{$limits->spent} {$failed->reason}"))->failedAs($failure), $fallback, $found);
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
