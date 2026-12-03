<?php

namespace App\Domain\Sms\Drivers\Fake;

use App\Domain\Company\Numbers\Fake\FakeAssistantNumbers;
use App\Domain\Sms\Drivers\SmsDriver;
use App\Domain\Sms\SmsMessage;
use App\Domain\Sms\SmsResult;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;

/**
 * SMS nikam neposílá: zprávu si pamatuje pro testy a lokálně ji zapíše do logu,
 * aby šel kód z SMS přečíst při vývoji. Mimo prostředí `local` do logu nepíše nic.
 * Každou zprávu „přijme“ pod vlastním ID, jako by ji přijal poskytovatel.
 */
final class FakeSmsSender implements SmsDriver
{
    /** @var list<array{phone: string, text: string, from: string, reference: ?string}> */
    private array $sent = [];

    public function name(): string
    {
        return 'fake';
    }

    /** Smyšlená čísla parťáka: SMS místnosti fungují i bez konfigurace Vonage. */
    public function assistantNumbers(): string
    {
        return FakeAssistantNumbers::class;
    }

    public function send(SmsMessage $message): SmsResult
    {
        $this->sent[] = ['phone' => $message->to, 'text' => $message->text, 'from' => $message->from, 'reference' => $message->reference];

        if (app()->environment('local')) {
            Log::info("Fake SMS pro {$message->to} (z {$message->from}): {$message->text}");
        }

        return SmsResult::accepted($this->name(), (string) Str::uuid7());
    }

    /**
     * Fake nikam neposílá: zprávu „doručí“ jen tam, kde ji čte vývojář z logu (`local`) nebo test z paměti (`testing`).
     * Dokud je v produkci tento ovladač, portál „Přijímám“ nenabízí; skutečný operátor (`SMS_DRIVER=vonage`) doručuje.
     */
    public function delivers(): bool
    {
        return app()->environment(['local', 'testing']);
    }

    /** @return list<array{phone: string, text: string, from: string, reference: ?string}> */
    public function sent(): array
    {
        return $this->sent;
    }

    /** Text poslední zprávy na číslo, nebo null. */
    public function lastTo(string $phone): ?string
    {
        foreach (array_reverse($this->sent) as $message) {
            if ($message['phone'] === $phone) {
                return $message['text'];
            }
        }

        return null;
    }
}
