<?php

namespace App\Domain\Proposals\Commands\CustomerReply\Contents\OwnText;

use App\Domain\Actions\PayloadFields;
use App\Domain\Proposals\Commands\ApprovedCommand;
use App\Domain\Proposals\Commands\CustomerReply\Contents\ReplyContent;
use App\Domain\Rooms\InitiatedBy;
use App\Domain\Rooms\Outbound\CustomerStop;
use App\Domain\Rooms\Outbound\Origins\MessageOrigin;
use App\Domain\Rooms\Outbound\Origins\MessageOrigins;

/**
 * Vlastní text Báry ke schválení (`write_customer` v tahu řemeslníka, když dohoda říká „zeptej se“, #2072): `text` je
 * zpráva, jak prošla kontrolou tvrzení a jak ji řemeslník na kartě viděl, nepovinné `topic` téma, které u ní Bára
 * označila. Zpráva je vždy Bářina, i na jeho pokyn (zakladatel 17. 12. 2026: „Vždy Bářina (Doporučeno)“): jde s původem
 * z karty (`tradesman`: po souhlasu hned, v noci „Ráno v …“), ale autor je parťák, takže převzetí jí dá oznámení AI
 * a při prvním kontaktu i firmu. Tvrzení se po schválení znovu nekontrolují: kontrola proběhla před kartou a řemeslník
 * text schválil.
 *
 * Zákaz kontaktu, „nikdy nezahajuj“ a „mluvím jen já“ ale platí i při schválení, ať přišly kdykoli (zakladatel
 * 17. 12. 2026: zákaz se ruší změnou pravidla, ne schválením karty): stejná pravidla jako pro Bářin vlastní text při
 * volání ({@see CustomerStop::of()} s původem `assistant`, téma podle {@see CustomerStop::agreementTopic()}). Původ
 * `tradesman` je kvůli tichým hodinám a stropu nedrží, proto je drží obsah.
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
        PayloadFields::only($reply, ['text'], ['topic'], 'invalid_payload');
        PayloadFields::text($reply, 'text', 'invalid_payload');
        if (array_key_exists('topic', $reply)) {
            PayloadFields::text($reply, 'topic', 'invalid_payload');
        }
    }

    /**
     * Pravidla se berou z kontejneru až tady: příkaz drží registr celý běh workeru.
     *
     * TODO(#2064): pravidla drží jen v okamžiku schválení. Zpráva schválená s volbou „Ráno v …“ čeká ve frontě s původem
     * `tradesman` a převzetí (`ClaimMessage`) podle něj zákaz kontaktu, „nikdy nezahajuj“ ani „mluvím jen já“ nedrží, takže
     * zákaz, který přijde mezi schválením a ranním odesláním, ji nezastaví. Pojistka patří k zařazení a převzetí (příznak
     * zprávy podobný `allowed_when_silent`); rozhodne zakladatel u #2064 (review #2077, kolo 2).
     */
    public function refusal(ApprovedCommand $command, array $reply, ?string $replyTo): ?string
    {
        $topic = is_string($reply['topic'] ?? null) ? $reply['topic'] : null;

        return CustomerStop::of(
            $command->subject->id,
            app(MessageOrigins::class)->of(InitiatedBy::Assistant),
            allowedWhenSilent: false,
            topic: CustomerStop::agreementTopic(null, $topic),
        )?->text;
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
