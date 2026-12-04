<?php

namespace App\Domain\Rooms\InboundQuarantine;

use App\Domain\Quarantine\ModelQuarantine;
use App\Domain\Rooms\Inbox;
use Carbon\CarbonImmutable;
use DateTimeInterface;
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
 * - Opakuje se podle `retryUntil()`, ne podle počtu pokusů, aby pád workeru zprávu nezasekl; výjimky (databáze)
 *   drží `#[MaxExceptions]` a backoff fronty. Karanténa sama nevyhazuje, výpadek modelu je nepřečtená zpráva.
 * - Model se znovu zavolá jen tehdy, když pokus spadl mezi odpovědí modelu a zápisem výsledku; zprávu, která už
 *   nečeká, další pokus nečte.
 * - Po vyčerpání pokusů ({@see failed()}) se zpráva uloží jako nepřečtená, ať tah nečeká navždy (ochrana #105).
 */
#[MaxExceptions(3)]
final class ScreenInboundMessage implements ShouldQueue
{
    use Queueable;

    /** Jak dlouho od odeslání smí job čekat a opakovat se (moje rozhodnutí, jako lhůta jobu tahu). */
    public const int RETRY_MINUTES = 10;

    public const string QUEUE = 'assistant';

    public function __construct(
        public string $companyId,
        public string $messageId,
    ) {
        $this->onQueue(self::QUEUE);
    }

    public function retryUntil(): DateTimeInterface
    {
        return CarbonImmutable::now()->addMinutes(self::RETRY_MINUTES);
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
            Log::critical('Zpráva zůstala čekat na karanténu, tah na ni nezačne.', [
                'company_id' => $this->companyId, 'message_id' => $this->messageId, 'exception' => $e,
            ]);
        }
    }
}
