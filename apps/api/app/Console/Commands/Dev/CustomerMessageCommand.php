<?php

namespace App\Console\Commands\Dev;

use App\Domain\Company\Membership;
use App\Domain\Rooms\Channels\Channels;
use App\Domain\Rooms\Channels\Storefront\StorefrontMessages;
use App\Domain\Rooms\Inbox;
use App\Domain\Rooms\IncomingMessage;
use App\Support\Tenancy\CompanyContext;
use Illuminate\Support\Str;

/**
 * Simulátor zákazníka (#545): zpráva zákazníka jde do {@see Inbox::receive()} jako od
 * skutečného kanálu, jen s falešným poskytovatelem. Žádná druhá cesta do místnosti: kanál,
 * normalizaci odesílatele, párování s člověkem i tah Báry řeší doména stejně jako u webhooku.
 *
 * `--from` je odesílatel tak, jak ho pošle poskytovatel kanálu (číslo u SMS, adresa u e-mailu).
 * Kanál, který odesílatele identifikátorem neoznačuje (výloha), `--from` použije jako simulovanou
 * relaci prohlížeče a zprávy z ní patří témuž člověku.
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
        {--from= : Číslo u SMS, adresa u e-mailu nebo označení relace výlohy}
        {--channel=sms : Kanál zprávy: storefront, sms nebo email}';

    protected $description = 'Jen místně: pošle zprávu zákazníka přes Inbox jako ze skutečného kanálu s falešným poskytovatelem.';

    public function handle(Inbox $inbox, Channels $channels, StorefrontMessages $storefront): int
    {
        if ($this->refused() || ($companyId = $this->companyId()) === null) {
            return self::FAILURE;
        }
        [$from, $channel, $text] = [$this->option('from'), $this->option('channel'), $this->argument('text')];
        if (! is_string($from) || trim($from) === '') {
            $this->error('Zadej --from s odesílatelem zprávy nebo označením relace výlohy.');

            return self::FAILURE;
        }
        if (! in_array($channel, self::CHANNELS, true)) {
            $this->error('--channel musí být '.implode(', ', self::CHANNELS).'.');

            return self::FAILURE;
        }

        $received = $channels->get($channel)->senderIdentifierType() === null
            ? $storefront->receive($companyId, $from, $text, self::PROVIDER)
            : $inbox->receive($companyId, new IncomingMessage(
                channel: $channel,
                provider: self::PROVIDER,
                providerMessageId: (string) Str::uuid7(),
                body: $text,
                senderAddress: $from,
                recipientUserId: CompanyContext::run($companyId, fn () => Membership::eldestOwner($companyId)),
            ));

        if ($received->roomId === null) {
            $this->error('Inbox zprávu nepřijal: '.($received->reason ?? "odesílatele vyřadil filtr {$received->excludedBy}."));

            return self::FAILURE;
        }

        $this->info("Zpráva {$received->messageId} kanálem {$channel} je v místnosti {$received->roomId}.");
        $this->line('Člověk: '.($received->senderPersonId ?? 'žádný (odesílatel je neplatný)'));
        $this->line("Odpověď Báry: php artisan dev:customer-messages --company={$companyId} --follow");

        return self::SUCCESS;
    }
}
