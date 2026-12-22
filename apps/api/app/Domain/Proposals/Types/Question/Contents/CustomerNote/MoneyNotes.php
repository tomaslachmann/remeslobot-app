<?php

namespace App\Domain\Proposals\Types\Question\Contents\CustomerNote;

use App\Domain\Proposals\CustomerMoneyNotes;
use App\Domain\Proposals\Proposal;
use App\Domain\Proposals\SettlementOutcome;
use App\Domain\Proposals\Subjects\Room\RoomSubject;
use DateTimeInterface;
use Illuminate\Database\Eloquent\Builder;

/**
 * Poznámky zákazníka o penězích, čekající nebo vyřízené (#1522). Jediná definice pro připomínku platby: co Bára smí
 * nabídnout, co smí odejít po schválení karty, co smí odejít z fronty, čí odpověď budí myšlení a kterou odpověď Bára
 * najde ve složce. Že je poznámka o penězích, říká příznak
 * `about_money`; poznámka bez něj (položená před #989) je o penězích, stejně jako u paměti
 * ({@see CustomerNoteContent}). Co v ní zákazník píše a co řemeslník odpověděl, kód nečte. Čte ve firmě volajícího.
 * Zbytek aplikace se ptá přes {@see CustomerMoneyNotes}.
 */
final class MoneyNotes implements CustomerMoneyNotes
{
    public function waitIn(string $roomId): bool
    {
        return self::aboutMoney(RoomSubject::openIn($roomId))->exists();
    }

    /** `proposals.created_at` je na celé sekundy, proto se porovnává od začátku sekundy `$since`. */
    public function raisedSince(string $roomId, DateTimeInterface $since): bool
    {
        return self::aboutMoney(RoomSubject::in($roomId))->where('created_at', '>=', $since->format('Y-m-d H:i:sP'))->exists();
    }

    /** @return Builder<Proposal> */
    public function answeredIn(string $roomId): Builder
    {
        return self::aboutMoney(RoomSubject::in($roomId))->where('outcome', SettlementOutcome::Answered);
    }

    /**
     * Je poznámka s obsahem `$payload` o penězích? Totéž pravidlo jako v dotazu ({@see self::aboutMoney()}): bez
     * příznaku ano.
     *
     * @param  array<string, mixed>  $payload  uložený obsah poznámky
     */
    public static function flagged(array $payload): bool
    {
        return ($payload['about_money'] ?? null) !== false;
    }

    /**
     * @template TModel of \Illuminate\Database\Eloquent\Model
     *
     * @param  Builder<TModel>  $proposals
     * @return Builder<TModel>
     */
    private static function aboutMoney(Builder $proposals): Builder
    {
        return $proposals->where('type', 'question')->where('payload->kind', CustomerNoteContent::NAME)
            ->where(fn (Builder $query) => $query->whereNull('payload->about_money')->orWhere('payload->about_money', true));
    }
}
