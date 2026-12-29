<?php

namespace App\Domain\Proposals\Commands\CustomerReply\Contents;

use App\Domain\Actions\Rejection;
use App\Domain\Proposals\Commands\ApprovedCommand;
use App\Domain\Proposals\Commands\CustomerReply\CustomerReplyCommand;
use App\Domain\Proposals\Commands\CustomerReply\ReplyRoute;
use App\Domain\Rooms\Outbound\CustomerStop;
use App\Domain\Rooms\Outbound\Origins\MessageOrigin;
use App\Domain\Rules\Authorization\Consent;
use App\Support\Registry\Named;
use Carbon\CarbonImmutable;

/**
 * Obsah odpovědi na kartě `customer_reply` (#227): co odpověď nese a co se s ním děje při ověření karty, při
 * schválení a po odeslání. Druh je v obsahu návrhu (`content`), takže ho kryje otisk; příkaz
 * ({@see CustomerReplyCommand}) obsah jen najde v registru a nevětví se. Původ zprávy rozhoduje tah návrhu; obsah
 * řekne, jestli ho u karty bez tahu dokládá ({@see composedByCode()}) a jestli je text řemeslníkův ({@see writtenByTradesman()}).
 */
interface ReplyContent extends Named
{
    /**
     * Ověří odpověď `$reply` při vzniku karty; `$replyTo` je vstup místnosti, na který odpovídá.
     *
     * @param  array<string, mixed>  $reply
     *
     * @throws Rejection
     */
    public function validate(array $reply, ?string $replyTo): void;

    /**
     * Proč schválená odpověď neodejde, protože to, o co se opírá, mezitím přestalo platit (u vlastního textu Báry i pravidlo
     * zákazníka, které ho zastaví, #2072), nebo `null`. Příkaz pak vrátí odmítnutí `claims_changed` s tímto důvodem.
     *
     * @param  array<string, mixed>  $reply
     */
    public function refusal(ApprovedCommand $command, array $reply, ?string $replyTo): ?string;

    /**
     * Klíč a platnost odchozí zprávy, se kterou schválená odpověď `$reply` odejde; volá se až po {@see refusal()} bez
     * důvodu. Zpráva ze šablony nese klíč a platnost jako při provedení (#227), ať ji přeověření před odesláním
     * (termín, který přestal platit, lhůta, kterou slibuje) zastaví stejně; jinak je to klíč příkazu bez platnosti.
     * `held_as_assistant` říká, že zprávu zahajuje Bára sama (vlastní text, #2064): pravidla zákazníka, která drží
     * {@see refusal()} při schválení, pak drží i frontu až do odeslání; bez klíče ne.
     * `released_by_tradesman` k tomu říká, že zákazy řemeslníka (dohodu a „mluvím jen já“) pustilo jeho „ano“ k téhle zprávě;
     * zákaz kontaktu od zákazníka ji drží dál. `consent` je souhlas, který schválením dostane, když jím není obyčejné „ano“
     * ({@see Consent::MemberException}: řemeslník jí pustil vlastní dohodu, „mluvím jen já“ ji drží dál). Dohodu, která začne platit až po něm, to „ano“ nepustí ({@see CustomerStop::forbidding()}).
     *
     * @param  array<string, mixed>  $reply
     * @return array{key: string, valid_until: CarbonImmutable|null, held_as_assistant?: bool, released_by_tradesman?: bool, consent?: Consent}
     */
    public function delivery(ApprovedCommand $command, array $reply): array;

    /**
     * Zakázka, o které odpověď `$reply` mluví, podle záznamu, který nese (#137); `null`, když žádný nemá: platí pak zakázka tahu
     * karty ({@see ReplyRoute::jobId()}). Z textu se nepozná. Čte ve firmě volajícího.
     *
     * @param  array<string, mixed>  $reply
     */
    public function jobId(array $reply): ?string;

    /**
     * Je schválený text zprávou řemeslníka (jeho jméno, bez oznámení AI, #1211), když zpráva jde s původem `$origin`?
     * Napsaná odpověď a šablona se řídí původem ({@see MessageOrigin::writtenByTradesman()}); vlastní text Báry je vždy
     * její, i na pokyn řemeslníka (#2072).
     */
    public function writtenByTradesman(MessageOrigin $origin): bool;

    /**
     * Skládá text zprávy kód a při schválení ho znovu ověří ({@see refusal()})? Kartu s ním pak smí založit i kód bez tahu a
     * schválená odejde hned ({@see ReplyRoute::origin()}); text od modelu musí doložit tah.
     */
    public function composedByCode(): bool;
}
