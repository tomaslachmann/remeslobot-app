<?php

namespace App\Domain\Assistant\Tools\SendCustomerTemplate\Notice;

use App\Domain\Assistant\AssistantTurn;
use App\Domain\Assistant\Tools\PendingNotice;
use App\Domain\Assistant\Tools\ToolRun;
use App\Domain\Assistant\Tools\WriteCustomer\OwnTextAgreement;
use App\Domain\Company\Principal\CustomerPersonas;
use App\Domain\People\Person;
use App\Domain\Rooms\Outbound\CustomerStop;
use App\Domain\Rooms\Outbound\Templates\MessageTemplate;
use App\Domain\Rooms\Outbound\Templates\MessageTemplates;
use App\Domain\Rooms\RoomMessage;
use App\Support\Tenancy\CompanyContext;

/**
 * Oznámení řemeslníkovi u „proveď a oznam“ šablony z myšlení (#227, vyčleněné z nástroje v review #1286 L6): co
 * zákazník dostane, v rodě persony firmy. Při provedení s textem vykreslené šablony, v obnoveném tahu s textem
 * zprávy uložené pod klíčem (review #1286 L1), protože obnova zprávu znovu neskládá.
 *
 * Po předání zná oznámení i stav zařazené zprávy ({@see queued()}, vlastní text `write_customer`, #2023): zpráva, kterou
 * odchozí zprávy zdržely na okno zpráv (`held_until`), „odejde, jakmile to dovolí okno“; ostatní odchází hned.
 *
 * Šablona, kterou Bára zahájila sama bez „proveď a oznam“ ({@see pending()}), má oznámení vlastní (zakladatel 17. 12. 2026:
 * „Jméno a co udělala (Doporučeno)“): co zpráva je ({@see MessageTemplate::noticeLabel()}), komu (jméno, jak ho ukazují
 * karty, {@see Person::shownName()}, v 1. pádě, ať nic neskloňuje kód) a celý text. Zpráva zdržená na okno zpráv je
 * „připravená“ a odejde, „pokud se do té doby nic nezmění“: přeověření ji ráno může stáhnout (review #2071 L1).
 */
final readonly class TemplateNotice
{
    /** Oznámení s textem zprávy: ženský, mužský tvar. */
    public const array NOTICE = ['Zákazníkovi jsem bez ptaní napsala (oblast máš povolenou), zpráva odejde, jakmile to dovolí okno zpráv: „%s“', 'Zákazníkovi jsem bez ptaní napsal (oblast máš povolenou), zpráva odejde, jakmile to dovolí okno zpráv: „%s“'];

    /** Oznámení o zprávě, která na okno zpráv nečeká a odchází hned: ženský, mužský tvar. */
    public const array SENT = ['Zákazníkovi jsem bez ptaní napsala (oblast máš povolenou): „%s“', 'Zákazníkovi jsem bez ptaní napsal (oblast máš povolenou): „%s“'];

    /** Oznámení o šabloně z vlastní iniciativy, která odchází hned (co, komu, text): ženský, mužský tvar. */
    public const array TEMPLATE_SENT = ['Sama jsem poslala %s – %s: „%s“', 'Sám jsem poslal %s – %s: „%s“'];

    /** Totéž o šabloně zdržené na okno zpráv, kterou přeověření ještě může stáhnout: ženský, mužský tvar. */
    public const array TEMPLATE_HELD = ['Sama jsem připravila %s – %s; odejde, jakmile to dovolí okno zpráv, pokud se do té doby nic nezmění: „%s“', 'Sám jsem připravil %s – %s; odejde, jakmile to dovolí okno zpráv, pokud se do té doby nic nezmění: „%s“'];

    /** Komu, když zákazník nemá jméno ani kontakt. */
    public const string UNNAMED = 'zákazník';

    public function __construct(private CustomerPersonas $personas, private MessageTemplates $templates) {}

    /**
     * Oznámení o šabloně, kterou Bára zahájila sama bez brány „proveď a oznam“ (neutrální šablona, #56), když ho dohoda
     * chce: totéž pravidlo jako u vlastního textu ({@see OwnTextAgreement::tells()}; zakladatel 17. 12. 2026 „Obojí řídí
     * dohoda (Doporučeno)“), s tématem šablony. Zprávu ze šablony `$template` do místnosti `$room` zákazníka `$personId`
     * zařazenou pod klíčem `$key` řekne až jádro tahu po předání ({@see TEMPLATE_SENT}, {@see TEMPLATE_HELD}); `null`, když
     * oznámení nemá být.
     */
    public function pending(ToolRun $run, ?string $room, ?string $personId, string $template, string $key): ?PendingNotice
    {
        return $room !== null && app(OwnTextAgreement::class)->tells($run, $room, $personId, CustomerStop::topicOf($template))
            ? new PendingNotice(fn (): string => $this->initiated($run->turn, $key, $personId, $template), null)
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
        $message = $this->message($turn, $key);

        return sprintf($this->wording($turn, $message, self::SENT, self::NOTICE), (string) $message?->body);
    }

    /** Oznámení po předání o šabloně `$template` z vlastní iniciativy pro zákazníka `$personId`, zařazené pod klíčem `$key`. */
    private function initiated(AssistantTurn $turn, string $key, ?string $personId, string $template): string
    {
        $message = $this->message($turn, $key);
        $name = $personId === null ? null : CompanyContext::run($turn->companyId, fn (): ?string => Person::query()->with('identifiers')->find($personId)?->shownName());

        return sprintf($this->wording($turn, $message, self::TEMPLATE_SENT, self::TEMPLATE_HELD), $this->templates->get($template)->noticeLabel(), $name ?? self::UNNAMED, (string) $message?->body);
    }

    private function message(AssistantTurn $turn, string $key): ?RoomMessage
    {
        return CompanyContext::run($turn->companyId, fn (): ?RoomMessage => RoomMessage::query()->where('idempotency_key', $key)->first(['body', 'held_until']));
    }

    /**
     * Znění podle stavu zprávy v rodě persony: `$sent`, když odchází hned, jinak `$held` (zdržená, nebo chybí).
     *
     * @param  array{string, string}  $sent
     * @param  array{string, string}  $held
     */
    private function wording(AssistantTurn $turn, ?RoomMessage $message, array $sent, array $held): string
    {
        return $this->personas->of($turn->companyId)->gender->pick(...($message !== null && $message->held_until === null ? $sent : $held));
    }
}
