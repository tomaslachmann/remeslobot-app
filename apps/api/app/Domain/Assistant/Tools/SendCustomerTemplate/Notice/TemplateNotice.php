<?php

namespace App\Domain\Assistant\Tools\SendCustomerTemplate\Notice;

use App\Domain\Assistant\AssistantTurn;
use App\Domain\Company\Principal\CustomerPersonas;
use App\Domain\Rooms\RoomMessage;
use App\Support\Tenancy\CompanyContext;

/**
 * Oznámení řemeslníkovi u „proveď a oznam“ šablony z myšlení (#227, vyčleněné z nástroje v review #1286 L6): co
 * zákazník dostane, v rodě persony firmy. Při provedení s textem vykreslené šablony, v obnoveném tahu s textem
 * zprávy uložené pod klíčem (review #1286 L1), protože obnova zprávu znovu neskládá.
 */
final readonly class TemplateNotice
{
    /** Oznámení s textem zprávy: ženský, mužský tvar. */
    public const array NOTICE = ['Zákazníkovi jsem bez ptaní napsala (oblast máš povolenou), zpráva odejde, jakmile to dovolí okno zpráv: „%s“', 'Zákazníkovi jsem bez ptaní napsal (oblast máš povolenou), zpráva odejde, jakmile to dovolí okno zpráv: „%s“'];

    public function __construct(private CustomerPersonas $personas) {}

    /** Oznámení o zprávě s textem `$text`. */
    public function told(AssistantTurn $turn, string $text): string
    {
        return sprintf($this->personas->of($turn->companyId)->gender->pick(...self::NOTICE), $text);
    }

    /** Oznámení v obnoveném tahu o zprávě, která pod klíčem `$key` už je; text je text uložené zprávy. */
    public function resumed(AssistantTurn $turn, string $key): string
    {
        $body = CompanyContext::run($turn->companyId, fn (): mixed => RoomMessage::query()->where('idempotency_key', $key)->value('body'));

        return $this->told($turn, is_string($body) ? $body : '');
    }
}
