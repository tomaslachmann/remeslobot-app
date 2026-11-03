<?php

namespace App\Domain\Rooms\Outbound\Dispatch;

use App\Domain\Rooms\Channels\Transports;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use Throwable;

/**
 * Plánovač odchozích zpráv (každou minutu) napříč firmami: odešle zprávy, kterým skončilo okno
 * na vrácení a tiché hodiny, dohledá zprávy `unknown` a zprávy, které po pádu workeru zůstaly
 * `dispatching` déle než {@see self::STALE_MINUTES} minut, prohlásí za `unknown`. Místa najde
 * úzká funkce `outbound_messages_due` (jen kanály s registrovaným odesláním), každá zpráva se
 * mění v akci své firmy. Selhání jedné zprávy nahlásí a pokračuje další.
 */
final class DispatchCommand extends Command
{
    /** Déle než timeout jobu fronty: tak dlouho se zpráva rozumně odesílá. */
    public const int STALE_MINUTES = 5;

    protected $signature = 'outbound:dispatch {--limit=500 : Kolik zpráv nejvýš zpracovat}';

    protected $description = 'Odešle a dohledá odchozí zprávy zákazníkům, na které přišla řada';

    public function handle(Dispatcher $dispatcher, Transports $transports): int
    {
        /** @var list<object{company_id: string, id: string}> $due */
        $due = DB::select('select company_id, id from outbound_messages_due(?, ?, ?, ?, ?)', [
            now(),
            now()->subMinutes(self::STALE_MINUTES),
            Dispatcher::LOOKUPS,
            '{'.implode(',', $transports->names()).'}',
            (int) $this->option('limit'),
        ]);

        foreach ($due as $row) {
            try {
                $dispatcher->run((string) $row->company_id, (string) $row->id);
            } catch (Throwable $e) {
                report($e);
            }
        }
        $this->info('Odchozí zprávy: '.count($due).'.');

        return self::SUCCESS;
    }
}
