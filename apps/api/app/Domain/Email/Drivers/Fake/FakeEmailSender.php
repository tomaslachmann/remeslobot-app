<?php

namespace App\Domain\Email\Drivers\Fake;

use App\Domain\Email\Drivers\EmailDriver;
use App\Domain\Email\EmailAttachment;
use App\Domain\Email\EmailMessage;
use App\Domain\Rooms\Channels\DispatchResult;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;

/**
 * E-mail nikam neposílá: zprávu si pamatuje pro testy a lokálně ji zapíše do logu (u přílohy jméno a velikost, ne obsah),
 * ať jde při vývoji přečíst.
 * Mimo prostředí `local` do logu nepíše nic. Každou zprávu „přijme“ pod vlastním ID, jako by ji přijal poskytovatel.
 * Posílá ze smyšlené adresy ({@see self::ADDRESS}), která nikdy neodejde ven.
 */
final class FakeEmailSender implements EmailDriver
{
    /** Smyšlená adresa parťáka; doména `.invalid` nikdy nikam nevede (RFC 2606). */
    public const string ADDRESS = 'asistent@remeslobot.invalid';

    /** @var list<EmailMessage> */
    private array $sent = [];

    public function name(): string
    {
        return 'fake';
    }

    public function send(EmailMessage $message): DispatchResult
    {
        $this->sent[] = $message;

        if (app()->environment('local')) {
            $attached = implode(', ', array_map(fn (EmailAttachment $file): string => "{$file->fileName} (".strlen($file->content).' B)', $message->attachments));
            Log::info("Fake e-mail pro {$message->to} (z {$message->from}): {$message->text}".($attached === '' ? '' : " [příloha: {$attached}]"));
        }

        return DispatchResult::sent($this->name(), (string) Str::uuid7());
    }

    /**
     * Fake nikam neposílá: e-mail „doručí“ jen tam, kde ho čte vývojář z logu (`local`) nebo test z paměti
     * (`testing`), stejně jako falešné SMS.
     */
    public function delivers(): bool
    {
        return app()->environment(['local', 'testing']);
    }

    public function senderAddress(string $companyId): string
    {
        return self::ADDRESS;
    }

    /** @return list<EmailMessage> */
    public function sent(): array
    {
        return $this->sent;
    }
}
