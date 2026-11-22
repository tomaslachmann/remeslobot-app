<?php

namespace App\Domain\Proposals\Commands\CustomerReply\Contents\Written;

use App\Domain\Actions\Rejection;
use App\Domain\Actions\Result;
use App\Domain\Proposals\Commands\ApprovedCommand;
use App\Domain\Proposals\Commands\CustomerReply\ApprovedClaims;
use App\Domain\Proposals\Commands\CustomerReply\Contents\ReplyContent;
use App\Domain\Proposals\Commands\CustomerReply\CustomerReplyCommand;
use App\Domain\Proposals\Proposal;
use LogicException;

/**
 * Napsaná odpověď (`text`, u karty z `reply_customer` i `draft` se zástupnými místy a `claims`, #630): výchozí obsah
 * karty. Bez tvrzení odejde text, jak ho řemeslník schválil, ať ho napsal parťák v rozhovoru, diktát řemeslníka, nebo
 * myšlení (původ `assistant` s textem je otevřený pro #1281). S tvrzeními je port ({@see ApprovedClaims}) při schválení
 * ověří znovu a po odeslání zapíše nabídnuté časy (#714). Port se bere z kontejneru až tady: sahá na scoped služby.
 */
final readonly class WrittenReply implements ReplyContent
{
    public const string NAME = CustomerReplyCommand::WRITTEN;

    public function name(): string
    {
        return self::NAME;
    }

    public function validate(array $reply, ?string $replyTo): void
    {
        if ($replyTo === null && self::hasClaims($reply)) {
            throw new Rejection('invalid_payload', 'Odpověď s tvrzeními odpovídá na zprávu zákazníka.');
        }
    }

    public function refusal(ApprovedCommand $command, array $reply, ?string $replyTo): ?string
    {
        return self::hasClaims($reply) ? app(ApprovedClaims::class)->refusal($command->companyId, $command->subject->id, (string) $replyTo, $reply) : null;
    }

    /** Napsaná odpověď jde pod klíčem příkazu a platí stále. */
    public function delivery(ApprovedCommand $command, array $reply): array
    {
        return ['key' => $command->idempotencyKey, 'valid_until' => null];
    }

    public function sent(ApprovedCommand $command, array $reply, ?string $replyTo, Result $sent): void
    {
        if (! self::hasClaims($reply)) {
            return;
        }
        $offeredAt = Proposal::query()->whereKey($command->proposalId)->firstOrFail()->created_at?->toImmutable() ?? throw new LogicException('Návrh nemá čas vzniku.');
        app(ApprovedClaims::class)->recordApprovedOffers($command->companyId, $command->subject->id, (string) $replyTo, $reply, $sent, "{$command->idempotencyKey}:offers", $offeredAt);
    }

    /** @param  array<string, mixed>  $reply */
    private static function hasClaims(array $reply): bool
    {
        return ($reply['claims'] ?? []) !== [];
    }
}
