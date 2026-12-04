<?php

namespace App\Domain\Rooms\InboundQuarantine;

use App\Domain\Rooms\Inbox;
use App\Domain\Rooms\RoomTimeline;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use Throwable;

/**
 * Dočištění karantény (každou minutu, #1758): zprávu, která na karanténu čeká déle než
 * {@see ScreenInboundMessage::DEADLINE_MINUTES}, uloží jako nepřečtenou ({@see Inbox::giveUpScreening()}, ochrana #105)
 * a událost `room.message_screened` na ni spustí tah, aniž by zákazník musel psát znovu. Pokryje job, který se ztratil
 * nebo jehož úklid selhal, i zprávu, kterou konzument nedostal. Místa najde úzká funkce
 * `room_messages_awaiting_quarantine`, zápis jde akcí v kontextu firmy. Selhání jedné zprávy nahlásí a pokračuje další.
 */
final class StaleQuarantineCommand extends Command
{
    protected $signature = 'rooms:stale-quarantine {--limit=500 : Kolik zpráv nejvýš vyřídit}';

    protected $description = 'Uloží jako nepřečtené zprávy, které na karanténu čekají déle než její lhůta';

    public function handle(Inbox $inbox, RoomTimeline $timeline): int
    {
        // Stáří na hodinách databáze, jako `created_at` zprávy (#756 A5).
        $before = $timeline->clock()->subMinutes(ScreenInboundMessage::DEADLINE_MINUTES);
        /** @var list<object{company_id: string, id: string}> $stale */
        $stale = DB::select('select company_id, id from room_messages_awaiting_quarantine(?, ?)', [$before, (int) $this->option('limit')]);

        foreach ($stale as $row) {
            try {
                $inbox->giveUpScreening((string) $row->company_id, (string) $row->id);
            } catch (Throwable $e) {
                report($e);
            }
        }
        $this->info('Zprávy po lhůtě karantény: '.count($stale).'.');

        return self::SUCCESS;
    }
}
