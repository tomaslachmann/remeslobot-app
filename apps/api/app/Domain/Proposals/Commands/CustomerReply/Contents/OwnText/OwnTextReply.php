<?php

namespace App\Domain\Proposals\Commands\CustomerReply\Contents\OwnText;

use App\Domain\Actions\PayloadFields;
use App\Domain\Proposals\Commands\ApprovedCommand;
use App\Domain\Proposals\Commands\CustomerReply\Contents\ReplyContent;
use App\Domain\Rooms\Outbound\Origins\MessageOrigin;

/**
 * Vlastní text Báry ke schválení (`write_customer` v tahu řemeslníka, když dohoda říká „zeptej se“, #2072): `text` je
 * zpráva, jak prošla kontrolou tvrzení a jak ji řemeslník na kartě viděl. Zpráva je vždy Bářina, i na jeho pokyn
 * (zakladatel 17. 12. 2026: „Vždy Bářina (Doporučeno)“): jde s původem z karty (`tradesman`: po souhlasu hned, v noci
 * „Ráno v …“), ale autor je parťák, takže převzetí jí dá oznámení AI a při prvním kontaktu i firmu. Po schválení se text
 * znovu nekontroluje: kontrola proběhla před kartou a řemeslník ho schválil.
 */
final readonly class OwnTextReply implements ReplyContent
{
    public const string NAME = 'own_text';

    public function name(): string
    {
        return self::NAME;
    }

    public function validate(array $reply, ?string $replyTo): void
    {
        PayloadFields::only($reply, ['text'], [], 'invalid_payload');
        PayloadFields::text($reply, 'text', 'invalid_payload');
    }

    public function refusal(ApprovedCommand $command, array $reply, ?string $replyTo): ?string
    {
        return null;
    }

    /** Vlastní text jde pod klíčem příkazu a platí stále. */
    public function delivery(ApprovedCommand $command, array $reply): array
    {
        return ['key' => $command->idempotencyKey, 'valid_until' => null];
    }

    public function writtenByTradesman(MessageOrigin $origin): bool
    {
        return false;
    }
}
