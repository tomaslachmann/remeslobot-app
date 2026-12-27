<?php

namespace App\Domain\Proposals\Commands\CustomerReply\Contents\Template;

use App\Domain\Actions\PayloadFields;
use App\Domain\Actions\Rejection;
use App\Domain\Proposals\Commands\ApprovedCommand;
use App\Domain\Proposals\Commands\CustomerReply\Contents\OwnText\OwnTextReply;
use App\Domain\Proposals\Commands\CustomerReply\Contents\ReplyContent;
use App\Domain\Proposals\Commands\CustomerReply\CustomerReplyCommand;
use App\Domain\Proposals\Commands\CustomerReply\ReplyRoute;
use App\Domain\Proposals\Types\CommandCall;
use App\Domain\Rooms\InitiatedBy;
use App\Domain\Rooms\Outbound\Links\MessageLinkRef;
use App\Domain\Rooms\Outbound\Origins\MessageOrigin;

/**
 * Zpráva ze šablony (karta „navrhni“ u `send_customer_template`, #227, i karta, kterou po odpovědi řemeslníka založí
 * kód, #1522): `text` je šablona vykreslená
 * s tvrzeními, jak ji řemeslník na kartě viděl, `template` jméno šablony a `ids` ID záznamů k tvrzením podle druhu.
 * Při schválení ji port ({@see ApprovedTemplates}) ověří znovu; když tvrzení přestala platit, zpráva neodejde
 * (`claims_changed`). Port se bere z kontejneru až tady: sahá na scoped služby.
 */
final readonly class TemplateReply implements ReplyContent
{
    public const string NAME = 'template';

    /**
     * Odložený příkaz karty se zprávou ze šablony: jediné místo, kde se skládá, ať kartu založí tah, nebo kód. Schválená
     * odejde hned jako zpráva z rozhovoru (`tradesman`, zakladatel 23. 12. 2026: „Odejde hned jako z rozhovoru
     * (Doporučeno)“), ať ji založil tah, nebo kód ({@see ReplyRoute::origin()}, {@see self::composedByCode()}).
     * Vstup zákazníka zpráva nemá (nikomu neodpovídá, zahajuje).
     *
     * @param  array<string, string>  $ids
     * @param  MessageLinkRef|null  $link  odkaz šablony s odkazem (#56): text nese jen zástupné místo, odešle ho {@see ApprovedReply}
     */
    public static function command(string $text, string $template, array $ids, ?MessageLinkRef $link = null): CommandCall
    {
        $reply = ['text' => $text, 'template' => $template, 'ids' => $ids, ...($link === null ? [] : ['link' => ['kind' => $link->kind, 'ref' => $link->ref]])];

        return CustomerReplyCommand::call(InitiatedBy::Tradesman, $reply, null, self::NAME);
    }

    public function name(): string
    {
        return self::NAME;
    }

    public function validate(array $reply, ?string $replyTo): void
    {
        PayloadFields::only($reply, ['text', 'template', 'ids'], ['link'], 'invalid_payload');
        PayloadFields::text($reply, 'text', 'invalid_payload');
        PayloadFields::text($reply, 'template', 'invalid_payload');
        if (array_key_exists('link', $reply)) {
            $link = PayloadFields::object($reply, 'link', 'invalid_payload');
            PayloadFields::only($link, ['kind', 'ref'], [], 'invalid_payload');
            PayloadFields::text($link, 'kind', 'invalid_payload');
            PayloadFields::text($link, 'ref', 'invalid_payload');
        }
        foreach (PayloadFields::object($reply, 'ids', 'invalid_payload') as $kind => $id) {
            if (! is_string($id)) {
                throw new Rejection('invalid_payload', "Tvrzení {$kind} šablony nemá ID záznamu.");
            }
        }
    }

    public function refusal(ApprovedCommand $command, array $reply, ?string $replyTo): ?string
    {
        return app(ApprovedTemplates::class)->refusal($command->companyId, $command->proposalId, $reply);
    }

    /**
     * Klíč a platnost zprávy skládá port stejně jako provedení (klíč s ID termínu, lhůta šablony). Zahajuje ji Bára:
     * pravidla zákazníka ji drží až do odeslání jako vlastní text ({@see OwnTextReply::delivery()}).
     */
    public function delivery(ApprovedCommand $command, array $reply): array
    {
        return [...app(ApprovedTemplates::class)->delivery($command->companyId, $command->proposalId, $command->idempotencyKey, $reply), 'held_as_assistant' => true];
    }

    public function jobId(array $reply): ?string
    {
        return app(ApprovedTemplates::class)->jobId($reply);
    }

    /** Šablona je vždy zpráva parťáka, i když ji řemeslník schválil. */
    public function writtenByTradesman(MessageOrigin $origin): bool
    {
        return false;
    }

    public function composedByCode(): bool
    {
        return true;
    }
}
