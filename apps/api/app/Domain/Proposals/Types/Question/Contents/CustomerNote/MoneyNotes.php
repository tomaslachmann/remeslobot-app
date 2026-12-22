<?php

namespace App\Domain\Proposals\Types\Question\Contents\CustomerNote;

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
 */
final class MoneyNotes
{
    /** Čeká u zákazníka z místnosti `$roomId` (i ve sloučených) na odpověď řemeslníka? */
    public static function waitIn(string $roomId): bool
    {
        return self::aboutMoney(RoomSubject::openIn($roomId))->exists();
    }

    /**
     * Přišla od zákazníka z místnosti `$roomId` poznámka od okamžiku `$since`, ať ji řemeslník mezitím vyřídil jakkoli?
     * `proposals.created_at` je na celé sekundy, proto se porovnává od začátku sekundy `$since`.
     */
    public static function raisedSince(string $roomId, DateTimeInterface $since): bool
    {
        return self::aboutMoney(RoomSubject::in($roomId))->where('created_at', '>=', $since->format('Y-m-d H:i:sP'))->exists();
    }

    /**
     * Na které poznámky o penězích z místnosti `$roomId` (i sloučených) řemeslník odpověděl. Dotaz si volající omezí a
     * seřadí sám.
     *
     * @return Builder<Proposal>
     */
    public static function answeredIn(string $roomId): Builder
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
