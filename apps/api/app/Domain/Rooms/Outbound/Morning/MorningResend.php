<?php

namespace App\Domain\Rooms\Outbound\Morning;

use App\Domain\Rooms\MessageDirection;
use App\Domain\Rooms\Outbound\Actions\RequeueMessage;
use App\Domain\Rooms\Outbound\Origins\MessageOrigins;
use App\Domain\Rooms\RoomMessage;
use Carbon\CarbonImmutable;
use Illuminate\Support\Str;

/**
 * „Ráno v …“ u karty „Poslat znovu?“ / „Poslat i tak?“ (#465): nový pokus odchozí zprávy po souhlasu
 * ({@see RequeueMessage}) počká na okno zprávy samé (`send_window`), stejně jako zařazení. Ráno je
 * z {@see MorningSend}; tady jen to, co o volbě říká zpráva: její okno a původ. Čte ve firmě z kontextu (RLS).
 */
final readonly class MorningResend
{
    public function __construct(private MorningSend $morning, private MessageOrigins $origins) {}

    /**
     * Kdy by nový pokus zprávy `$messageId` s volbou teď odešel; `null` = volba se nenabízí: přes den, firma
     * okno vypnula, zprávu (třeba Báry, `assistant`) drží tiché hodiny i bez volby, nebo zpráva není.
     */
    public function at(string $companyId, string $messageId): ?CarbonImmutable
    {
        $message = self::message($messageId);
        if ($message?->send_window === null || $message->initiated_by === null || $this->origins->of($message->initiated_by)->heldByQuietHours()) {
            return null;
        }

        return $this->morning->forCompany($companyId, $message->send_window);
    }

    /** Firma okno zprávy `$messageId` vypnula, nový pokus s volbou by nikdy neodešel ({@see MorningSend::closed()}). */
    public function closed(string $companyId, string $messageId): bool
    {
        $message = self::message($messageId);

        return $message?->send_window !== null && $this->morning->closed($companyId, $message->send_window);
    }

    private static function message(string $messageId): ?RoomMessage
    {
        return Str::isUuid($messageId)
            ? RoomMessage::query()->whereKey($messageId)->where('direction', MessageDirection::Outbound)->first(['id', 'initiated_by', 'send_window'])
            : null;
    }
}
