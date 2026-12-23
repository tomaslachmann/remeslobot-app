<?php

namespace App\Domain\Rooms\Channels\Email;

use App\Domain\Email\EmailImage;
use App\Domain\Rooms\Channels\OutgoingMessage;
use App\Domain\Rooms\Outbound\TemplateImages\TemplateImages;
use App\Domain\Rooms\RoomMessage;
use App\Support\Tenancy\CompanyContext;
use Throwable;

/**
 * Obrázky v těle odchozího e-mailu (#1595): jediné místo, kde vznikají, pro každou zprávu, která odchází e-mailem.
 * Obrázek dá jen šablona s modulem v registru {@see TemplateImages} (platební QR faktury); volná zpráva, „Píšu sám“
 * i šablona bez modulu odejdou jen s textem. Čte se při každém pokusu z uložené zprávy, takže „Poslat znovu?“ téže
 * zprávy vloží tentýž obrázek.
 *
 * Obrázek odeslání nikdy nezdrží (stejné pravidlo jako příloha, {@see EmailAttachments}): když ho záznam nemá nebo
 * jeho čtení selže, e-mail odejde jen s textem a odkazem.
 */
final readonly class EmailImages
{
    /** Přípona jména souboru obrázku (obrázkem je jen PNG). */
    public const string EXTENSION = '.png';

    public function __construct(private TemplateImages $templates) {}

    /** @return list<EmailImage> obrázky e-mailu se zprávou `$message`; bez obrázku prázdné */
    public function of(OutgoingMessage $message): array
    {
        try {
            return CompanyContext::run($message->companyId, function () use ($message): array {
                $stored = RoomMessage::query()->find($message->messageId);
                $module = $stored?->template === null ? null : $this->templates->find($stored->template);
                $png = $stored === null || $module === null ? null : $module->png($stored);

                return $module === null || $png === null || $png === ''
                    ? []
                    : [new EmailImage($module->name(), EmailAttachments::fileName($module->label(), self::EXTENSION), $png, $module->label())];
            });
        } catch (Throwable $e) {
            report($e);

            return [];
        }
    }
}
