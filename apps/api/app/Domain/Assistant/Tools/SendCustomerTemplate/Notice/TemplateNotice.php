<?php

namespace App\Domain\Assistant\Tools\SendCustomerTemplate\Notice;

use App\Domain\Assistant\AssistantTurn;
use App\Domain\Assistant\Tools\PendingNotice;
use App\Domain\Assistant\Tools\ToolRun;
use App\Domain\Assistant\Tools\WriteCustomer\OwnTextAgreement;
use App\Domain\Company\Principal\CustomerPersonas;
use App\Domain\Rooms\RoomMessage;
use App\Support\Tenancy\CompanyContext;

/**
 * Oznámení řemeslníkovi u „proveď a oznam“ šablony z myšlení (#227, vyčleněné z nástroje v review #1286 L6): co
 * zákazník dostane, v rodě persony firmy. Při provedení s textem vykreslené šablony, v obnoveném tahu s textem
 * zprávy uložené pod klíčem (review #1286 L1), protože obnova zprávu znovu neskládá.
 *
 * Po předání zná oznámení i stav zařazené zprávy ({@see queued()}, vlastní text `write_customer`, #2023): zpráva, kterou
 * odchozí zprávy zdržely na okno zpráv (`held_until`), „odejde, jakmile to dovolí okno“; ostatní odchází hned.
 */
final readonly class TemplateNotice
{
    /** Oznámení s textem zprávy: ženský, mužský tvar. */
    public const array NOTICE = ['Zákazníkovi jsem bez ptaní napsala (oblast máš povolenou), zpráva odejde, jakmile to dovolí okno zpráv: „%s“', 'Zákazníkovi jsem bez ptaní napsal (oblast máš povolenou), zpráva odejde, jakmile to dovolí okno zpráv: „%s“'];

    /** Oznámení o zprávě, která na okno zpráv nečeká a odchází hned: ženský, mužský tvar. */
    public const array SENT = ['Zákazníkovi jsem bez ptaní napsala (oblast máš povolenou): „%s“', 'Zákazníkovi jsem bez ptaní napsal (oblast máš povolenou): „%s“'];

    public function __construct(private CustomerPersonas $personas) {}

    /**
     * Oznámení o šabloně, kterou Bára zahájila sama bez brány „proveď a oznam“ (neutrální šablona, #56), když ho dohoda
     * chce: totéž pravidlo jako u vlastního textu ({@see OwnTextAgreement::tells()}; zakladatel 17. 12. 2026 „Obojí řídí
     * dohoda (Doporučeno)“). Zprávu do místnosti `$room` zákazníka `$personId` s tématem `$topic` zařazenou pod klíčem
     * `$key` řekne až jádro tahu po předání ({@see queued()}); `null`, když oznámení nemá být.
     */
    public function pending(ToolRun $run, ?string $room, ?string $personId, ?string $topic, string $key): ?PendingNotice
    {
        return $room !== null && app(OwnTextAgreement::class)->tells($run, $room, $personId, $topic)
            ? new PendingNotice(fn (): string => $this->queued($run->turn, $key), null)
            : null;
    }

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

    /**
     * Oznámení po předání o zprávě zařazené pod klíčem `$key`, podle jejího stavu: zdržená na okno zpráv ({@see NOTICE}),
     * nebo odchází hned ({@see SENT}). Text je text uložené zprávy, v novém i obnoveném tahu stejně.
     */
    public function queued(AssistantTurn $turn, string $key): string
    {
        $message = CompanyContext::run($turn->companyId, fn (): ?RoomMessage => RoomMessage::query()->where('idempotency_key', $key)->first(['body', 'held_until']));
        $wording = $message !== null && $message->held_until === null ? self::SENT : self::NOTICE;

        return sprintf($this->personas->of($turn->companyId)->gender->pick(...$wording), (string) $message?->body);
    }
}
