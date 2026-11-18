<?php

namespace Tests\Support\Rooms;

use App\Domain\Actions\Actions;
use App\Domain\Actions\Actor;
use App\Domain\Actions\Result;
use App\Domain\Company\Company;
use App\Domain\Rooms\AuthorKind;
use App\Domain\Rooms\Outbound\AiDisclosure;
use App\Domain\Rooms\Outbound\ApprovedReply;
use App\Domain\Rooms\Outbound\OutboundMessage;
use App\Domain\Rooms\Outbound\OutboundMessages;
use App\Support\Tenancy\CompanyContext;
use Illuminate\Support\Str;

/**
 * Odchozí zprávy (#36) v testu: zapamatují si, co dostaly, a zprávu zapíšou do místnosti jako
 * odchozí zprávu parťáka akcí se zadaným klíčem (šablonu vykreslenou s personou, schválenou
 * odpověď jako JSON). Oznámení AI předřadí jako dispečer při převzetí: když parťák zákazníkovi
 * v kanálu ještě nic neodeslal. S `$rejectWith` zprávu odmítnou výsledkem, ne výjimkou; s `$rejectOnly`
 * jen zprávu s obsahem té třídy, nebo šablonu toho jména.
 */
final class RecordingOutbound implements OutboundMessages
{
    /** @var list<array{actor: Actor, message: OutboundMessage, key: string}> */
    public static array $sent = [];

    public static ?string $rejectWith = null;

    /** Třída obsahu, nebo jméno šablony. */
    public static ?string $rejectOnly = null;

    public static function reset(): void
    {
        self::$sent = [];
        self::$rejectWith = null;
        self::$rejectOnly = null;
        app()->bind(OutboundMessages::class, self::class);
    }

    /** Zapíše do místnosti odchozí zprávu parťáka mimo tah; vrátí její ID. */
    public static function write(Company $company, string $roomId): string
    {
        $result = app(Actions::class)->run(Actor::assistant($company->id), new WriteOutbound($roomId, 'sms', 'Ozvu se.', 'reply'), 'test:outbound:'.Str::uuid7());

        return (string) $result->data['message_id'];
    }

    public function send(Actor $actor, OutboundMessage $message, string $idempotencyKey): Result
    {
        self::$sent[] = ['actor' => $actor, 'message' => $message, 'key' => $idempotencyKey];
        $body = $message->content instanceof ApprovedReply
            ? json_encode($message->content->reply, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE)
            : $message->content->text($message->persona);

        $owed = CompanyContext::run($message->companyId, fn () => AiDisclosure::owedIn($message->roomId, $message->channel));
        // Oznámení AI jen zprávě parťáka; text řemeslníka jde beze změny (kontrakt portu).
        $body = $owed && $message->content->author() === AuthorKind::Assistant ? AiDisclosure::text($message->persona)." {$body}" : $body;

        $rejected = self::$rejectOnly === null || $message->content instanceof self::$rejectOnly || self::template($message) === self::$rejectOnly;

        return app(Actions::class)->run(
            $actor,
            new WriteOutbound($message->roomId, $message->channel, $body, $message->initiatedBy->value, $rejected ? self::$rejectWith : null, idempotencyKey: $idempotencyKey, template: self::template($message)),
            $idempotencyKey,
        );
    }

    /** Jméno šablony zprávy, nebo `null`, když obsah šablona není. */
    public static function template(OutboundMessage $message): ?string
    {
        return $message->content->references()['template'] ?? null;
    }

    public function stored(Actor $actor, array $roomIds, string $body, ?string $channel, string $idempotencyKey, bool $waitsForWindow): ?Result
    {
        return null;
    }
}
