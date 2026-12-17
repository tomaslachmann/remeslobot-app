<?php

namespace App\Domain\Proposals\Commands\CustomerReply\Contents\Template;

use App\Domain\Actions\PayloadFields;
use App\Domain\Actions\Rejection;
use App\Domain\Proposals\Commands\ApprovedCommand;
use App\Domain\Proposals\Commands\CustomerReply\Contents\ReplyContent;
use App\Domain\Rooms\Outbound\Origins\MessageOrigin;

/**
 * Zpráva ze šablony z myšlení (karta „navrhni“ u `send_customer_template`, #227): `text` je šablona vykreslená
 * s tvrzeními, jak ji řemeslník na kartě viděl, `template` jméno šablony a `ids` ID záznamů k tvrzením podle druhu.
 * Při schválení ji port ({@see ApprovedTemplates}) ověří znovu; když tvrzení přestala platit, zpráva neodejde
 * (`claims_changed`). Port se bere z kontejneru až tady: sahá na scoped služby.
 */
final readonly class TemplateReply implements ReplyContent
{
    public const string NAME = 'template';

    public function name(): string
    {
        return self::NAME;
    }

    public function validate(array $reply, ?string $replyTo): void
    {
        PayloadFields::only($reply, ['text', 'template', 'ids'], [], 'invalid_payload');
        PayloadFields::text($reply, 'text', 'invalid_payload');
        PayloadFields::text($reply, 'template', 'invalid_payload');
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

    /** Klíč a platnost zprávy skládá port stejně jako provedení (klíč s ID termínu, lhůta šablony). */
    public function delivery(ApprovedCommand $command, array $reply): array
    {
        return app(ApprovedTemplates::class)->delivery($command->companyId, $command->proposalId, $command->idempotencyKey, $reply);
    }

    /** Šablona z myšlení je zpráva parťáka; čí je, říká původ jako u napsané odpovědi. */
    public function writtenByTradesman(MessageOrigin $origin): bool
    {
        return $origin->writtenByTradesman();
    }
}
