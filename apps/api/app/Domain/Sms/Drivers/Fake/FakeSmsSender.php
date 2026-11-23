<?php

namespace App\Domain\Sms\Drivers\Fake;

use App\Domain\Sms\Drivers\SmsDriver;
use Illuminate\Support\Facades\Log;

/**
 * SMS nikam neposílá: zprávu si pamatuje pro testy a lokálně ji zapíše do logu,
 * aby šel kód z SMS přečíst při vývoji. Mimo prostředí `local` do logu nepíše nic.
 */
final class FakeSmsSender implements SmsDriver
{
    /** @var list<array{phone: string, text: string}> */
    private array $sent = [];

    public function name(): string
    {
        return 'fake';
    }

    public function send(string $phone, string $text): void
    {
        $this->sent[] = ['phone' => $phone, 'text' => $text];

        if (app()->environment('local')) {
            Log::info("Fake SMS pro {$phone}: {$text}");
        }
    }

    /**
     * Fake nikam neposílá: zprávu „doručí“ jen tam, kde ji čte vývojář z logu (`local`) nebo test z paměti (`testing`).
     * TODO(#17): dokud je v produkci tento ovladač, portál „Přijímám“ nenabízí; skutečný operátor doručuje.
     */
    public function delivers(): bool
    {
        return app()->environment(['local', 'testing']);
    }

    /** @return list<array{phone: string, text: string}> */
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
