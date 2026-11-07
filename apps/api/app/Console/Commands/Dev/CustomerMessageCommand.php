<?php

namespace App\Console\Commands\Dev;

use App\Domain\Rooms\Channels\Channels;
use App\Domain\Rooms\Inbox;
use App\Domain\Rooms\IncomingMessage;
use Illuminate\Support\Str;

/**
 * Simulátor zákazníka (#545): zpráva zákazníka jde do {@see Inbox::receive()} jako od
 * skutečného kanálu, jen s falešným poskytovatelem. Žádná druhá cesta do místnosti: kanál,
 * normalizaci odesílatele, párování s člověkem i tah Báry řeší doména stejně jako u webhooku.
 *
 * `--from` je odesílatel tak, jak ho pošle poskytovatel kanálu (číslo u SMS, adresa u e-mailu).
 * Kanál, který odesílatele identifikátorem neoznačuje (výloha), ho nepoužije; zprávy z jednoho
 * `--from` pak drží v jedné místnosti klíč rozhovoru jako anonymní relace výlohy (#23).
 */
final class CustomerMessageCommand extends DevCommand
{
    /** Falešný poskytovatel příchozích zpráv simulátoru; s ID zprávy ji určuje jednoznačně. */
    public const string PROVIDER = 'dev';

    /**
     * Kanály, které simulátor umí (#545): na zprávu z nich Bára odpoví psaně. Hovor tah psaně
     * nespouští a sdílení vkládá řemeslník, ty simulátor odmítne.
     */
    public const array CHANNELS = ['storefront', 'sms', 'email'];

    protected $signature = 'dev:customer-message
        {text : Text zprávy zákazníka}
        {--company= : ID firmy, které zákazník píše}
        {--from= : Odesílatel jako od poskytovatele kanálu: +420… u SMS a výlohy, adresa u e-mailu}
        {--channel=sms : Kanál zprávy: storefront, sms nebo email}';

    protected $description = 'Jen místně: pošle zprávu zákazníka přes Inbox jako ze skutečného kanálu s falešným poskytovatelem.';

    public function handle(Inbox $inbox, Channels $channels): int
    {
        if ($this->refused() || ($companyId = $this->companyId()) === null) {
            return self::FAILURE;
        }
        [$from, $channel, $text] = [$this->option('from'), $this->option('channel'), $this->argument('text')];
        if (! is_string($from) || trim($from) === '') {
            $this->error('Zadej --from s odesílatelem zprávy (+420… nebo e-mail).');

            return self::FAILURE;
        }
        if (! in_array($channel, self::CHANNELS, true)) {
            $this->error('--channel musí být '.implode(', ', self::CHANNELS).'.');

            return self::FAILURE;
        }

        $received = $inbox->receive($companyId, new IncomingMessage(
            channel: $channel,
            provider: self::PROVIDER,
            providerMessageId: (string) Str::uuid7(),
            body: $text,
            senderAddress: $from,
            // Klíč rozhovoru jen kanálu, který odesílatele identifikátorem neoznačuje (relace výlohy):
            // neplatný odesílatel SMS nebo e-mailu má jako u webhooku každou zprávu ve vlastní místnosti.
            // TODO(#23): až výloha rozhodne, kdo je člověk relace, simulátor ji napodobí stejně.
            conversationKey: $channels->get($channel)->senderIdentifierType() === null ? 'dev-session:'.hash('sha256', $from) : null,
        ));

        if ($received->roomId === null) {
            $this->error('Inbox zprávu nepřijal: '.($received->reason ?? "odesílatele vyřadil filtr {$received->excludedBy}."));

            return self::FAILURE;
        }

        $this->info("Zpráva {$received->messageId} kanálem {$channel} je v místnosti {$received->roomId}.");
        $this->line('Člověk: '.($received->senderPersonId ?? 'žádný (kanál odesílatele neoznačuje, nebo je odesílatel neplatný)'));
        $this->line("Odpověď Báry: php artisan dev:customer-messages --company={$companyId} --follow");

        return self::SUCCESS;
    }
}
