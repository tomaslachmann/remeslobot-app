<?php

namespace App\Domain\Rooms\Outbound\Rechecks;

use App\Domain\Rooms\Outbound\Actions\ClaimMessage;
use App\Domain\Rooms\Outbound\OutboundStatus;
use App\Domain\Rooms\RoomMessage;
use App\Support\Registry\NamedRegistry;
use Illuminate\Database\Eloquent\Builder;

/**
 * Registr přeověření zahajovaných zpráv.
 *
 * @extends NamedRegistry<Recheck>
 */
final class Rechecks extends NamedRegistry
{
    /**
     * Zprávy `$messages` bez těch, které přeověření stáhlo, protože jejich obsah přestal platit: neodešly by ani se
     * souhlasem řemeslníka ({@see Recheck::askOnRetry()}). Taková zpráva zákazníkovi nic neřekla, takže se nepočítá
     * jako „tohle už dostal“ a zpráva o novém stavu odejít smí (review #1349 S2: omluva, které mezitím obsadili čas).
     * Stejně se nepočítá zpráva, kterou stáhla dohoda řemeslníka: Bára se ho má ještě týž den zeptat kartou (#2537), a
     * zpráva, kterou fronta stáhla neodeslanou po její platnosti ({@see ClaimMessage::PAST_VALID_UNTIL},
     * taky bez „Poslat i tak?“): připomínku termínu, která do lhůty neodešla, nahradí po „Ještě počkat“ připomínka
     * s novou lhůtou ještě týž den (#231). Nový pokus zprávy, o které se neví, jestli došla (`retries_unknown`), se počítá
     * vždy: první pokus zákazník možná dostal ({@see RoomMessage::mayHaveLeft()}, review #2238 S1).
     *
     * @param  Builder<RoomMessage>  $messages
     * @return Builder<RoomMessage>
     */
    public function withoutStale(Builder $messages): Builder
    {
        $stale = [ClaimMessage::PAST_VALID_UNTIL, ClaimMessage::AGREEMENT_FORBIDS, ClaimMessage::AGREEMENT_ASKS, ...array_map(fn (Recheck $recheck): string => $recheck->name(), array_values(array_filter($this->all(), fn (Recheck $recheck): bool => ! $recheck->askOnRetry())))];

        return $messages->where(fn (Builder $query) => $query->where('status', '!=', OutboundStatus::Withdrawn)->orWhereNull('status_reason')->orWhereNotIn('status_reason', $stale)->orWhere('retries_unknown', true));
    }

    /**
     * Stáhlo zprávu `$message` přeověření, protože její obsah přestal platit (totéž pravidlo jako {@see self::withoutStale()}),
     * a dnes zase platí, takže by s novým souhlasem řemeslníka odešla? Přeověření, u kterého to není totéž co platnost před
     * odesláním, odpoví samo ({@see HoldsAgain}). Volající drží zprávu zamčenou, když podle odpovědi zapisuje
     * ({@see Recheck::stillValid()}). Čte ve firmě z kontextu volajícího.
     */
    public function holdsAgain(RoomMessage $message): bool
    {
        return $this->withoutQuestion($message) !== null && $this->whyStale($message) === null;
    }

    /**
     * Stáhlo zprávu `$message` přeověření bez otázky „Poslat i tak?“ a její obsah pořád neplatí? Taková neodejde ani
     * s novým souhlasem řemeslníka: přeověření by ji stáhlo znovu. Vrátí proč, větou pro kartu; jinak `null`.
     */
    public function whyStale(RoomMessage $message): ?string
    {
        $recheck = $this->withoutQuestion($message);
        if ($recheck instanceof HoldsAgain) {
            return $recheck->whyNotAgain($message);
        }
        if ($recheck === null || $recheck->stillValid($message)) {
            return null;
        }

        return $recheck instanceof ExplainsStop ? $recheck->whyNotSent() : HoldsAgain::STALE;
    }

    /** Přeověření, které zprávu `$message` stáhlo a na „Poslat i tak?“ se neptá; jinak `null`. */
    private function withoutQuestion(RoomMessage $message): ?Recheck
    {
        $recheck = $message->status === OutboundStatus::Withdrawn ? $this->find((string) $message->status_reason) : null;

        return $recheck === null || $recheck->askOnRetry() ? null : $recheck;
    }

    protected function kind(): string
    {
        return 'Přeověření zprávy';
    }

    protected function type(): string
    {
        return Recheck::class;
    }
}
