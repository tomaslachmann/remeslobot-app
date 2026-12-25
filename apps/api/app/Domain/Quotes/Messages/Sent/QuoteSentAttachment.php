<?php

namespace App\Domain\Quotes\Messages\Sent;

use App\Domain\Actions\Actor;
use App\Domain\Documents\Rendering\RenderedPdfFile;
use App\Domain\Proposals\Commands\SendQuote\QuoteSentMessage;
use App\Domain\Quotes\Pdf\RenderedQuotePdf;
use App\Domain\Rooms\Outbound\TemplateAttachments\TemplateAttachment;
use App\Domain\Rooms\RoomMessage;

/**
 * PDF odeslané nabídky v příloze e-mailu se zprávou „Posílám nabídku“ (#2036; zakladatel 13. 12. 2026: „až půjde
 * e-mail, PDF i tam“). Verze je ta, o které zpráva je (z klíče zprávy, {@see QuoteSentMessage::revisionId()}); PDF je
 * uložený render té verze, tentýž soubor, jaký stahuje portál ({@see RenderedQuotePdf}), nic se negeneruje. Čte se za
 * systém firmy zprávy, takže verze jiné firmy je „PDF není“. Jméno souboru je předmět e-mailu téže zprávy
 * ({@see QuoteSentSubject}: „Nabídka – {schválený název zakázky}“, jinak „Nabídka“); příponu `.pdf` přidá jádro.
 * Jméno se skládá před otevřením souboru, ať výjimka v něm nenechá otevřený stream.
 */
final readonly class QuoteSentAttachment implements TemplateAttachment
{
    public function __construct(private RenderedQuotePdf $pdf, private QuoteSentSubject $subject) {}

    public function name(): string
    {
        return QuoteSentTemplate::NAME;
    }

    public function of(RoomMessage $message): ?RenderedPdfFile
    {
        $revision = self::revisionOf($message);
        if ($revision === null) {
            return null;
        }
        $name = $this->subject->of($message);
        $file = $this->pdf->read(Actor::system($message->company_id), $revision);

        return $file === null ? null : new RenderedPdfFile($file->stream, $name);
    }

    /** ID odeslané verze, o které zpráva „Posílám nabídku“ je; `null` u jiné zprávy. */
    public static function revisionOf(RoomMessage $message): ?string
    {
        return $message->idempotency_key === null ? null : QuoteSentMessage::revisionId($message->idempotency_key);
    }
}
