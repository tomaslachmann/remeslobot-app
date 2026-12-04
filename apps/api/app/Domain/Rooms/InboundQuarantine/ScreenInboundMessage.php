<?php

namespace App\Domain\Rooms\InboundQuarantine;

use App\Domain\Quarantine\ModelQuarantine;
use App\Domain\Rooms\Actions\SettleQuarantine;
use App\Domain\Rooms\Inbox;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Queue\Attributes\MaxExceptions;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * Karanténa příchozí zprávy před tahem (#1758, rozhodnutí orchestrátora z #1121): příjem zprávu uloží jako čekající
 * a odpoví poskytovateli hned, model volá až tenhle job ({@see Inbox::screen()}). Tah na zprávu začne po uložení
 * výsledku (`room.message_screened`).
 *
 * - Fronta `assistant`: její timeout pokryje obě volání karantény (výtka k latince, {@see ModelQuarantine}).
 * - Opakuje se podle počtu pokusů ({@see self::TRIES}), ne podle `retryUntil()`: lhůta počítaná od zařazení by job,
 *   který čekal ve frontě déle, při prvním převzetí rovnou ukončila, aniž by se karanténa zkusila. Pokus spotřebuje
 *   i pád workeru; výjimky (databáze) drží `#[MaxExceptions]` a backoff fronty. Karanténa sama nevyhazuje, výpadek
 *   modelu je nepřečtená zpráva.
 * - Model se zavolá znovu, když pokus spadl po odpovědi modelu a před zápisem výsledku: pád workeru i výjimka
 *   databáze v {@see SettleQuarantine}; nejvýš tolikrát, kolik pokusů job má. Zprávu, která už nečeká, další pokus nečte.
 * - Po vyčerpání pokusů ({@see failed()}) se zpráva uloží jako nepřečtená, ať tah nečeká navždy (ochrana #105).
 *   Když se to nepovede (nebo `failed()` vůbec neproběhne), uloží ji tak po {@see self::DEADLINE_MINUTES} minutách
 *   dočištění {@see StaleQuarantineCommand}. Pozdní výsledek jobu pak nic nepřepíše ({@see SettleQuarantine}).
 */
#[MaxExceptions(self::TRIES)]
final class ScreenInboundMessage implements ShouldQueue
{
    use Queueable;

    /** Pokusy jobu; jejich nejdelší trvání se musí vejít do {@see self::DEADLINE_MINUTES} (hlídá test). */
    public const int TRIES = 3;

    /**
     * Jak dlouho od příjmu smí zpráva čekat na karanténu (moje rozhodnutí, implementace): pak ji dočištění uloží jako
     * nepřečtenou a tah na ni začne. Jediná lhůta karantény; pokusy jobu se do ní vejdou.
     */
    public const int DEADLINE_MINUTES = 15;

    public const string QUEUE = 'assistant';

    public int $tries = self::TRIES;

    public function __construct(
        public string $companyId,
        public string $messageId,
    ) {
        $this->onQueue(self::QUEUE);
    }

    public function handle(Inbox $inbox): void
    {
        $inbox->screen($this->companyId, $this->messageId);
    }

    public function failed(?Throwable $exception = null): void
    {
        try {
            app(Inbox::class)->giveUpScreening($this->companyId, $this->messageId);
        } catch (Throwable $e) {
            Log::critical('Zprávu po karanténě nejde uložit jako nepřečtenou; uloží ji až dočištění po lhůtě.', [
                'company_id' => $this->companyId, 'message_id' => $this->messageId, 'exception' => $e,
            ]);
        }
    }
}
