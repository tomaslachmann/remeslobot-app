<?php

namespace App\Domain\Rooms\Channels\Email;

use App\Domain\Documents\Rendering\RenderedPdfFile;
use App\Domain\Email\EmailAttachment;
use App\Domain\Rooms\Channels\OutgoingMessage;
use App\Domain\Rooms\Outbound\TemplateAttachments\TemplateAttachments;
use App\Domain\Rooms\RoomMessage;
use App\Support\Tenancy\CompanyContext;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * Přílohy odchozího e-mailu (#2036): jediné místo, kde vznikají, pro každou zprávu, která odchází e-mailem. Přílohu dá
 * jen šablona s modulem v registru {@see TemplateAttachments} (PDF odeslané nabídky); volná zpráva, „Píšu sám“
 * i šablona bez modulu odejdou bez přílohy. Čte se při každém pokusu z uložené zprávy, takže „Poslat znovu?“ téže
 * zprávy přiloží totéž PDF.
 *
 * Příloha odeslání nikdy nezdrží (stejné pravidlo jako předmět, {@see EmailSubject}): PDF, které není (render čeká
 * nebo selhal), je větší než {@see self::MAX_BYTES}, nebo jehož čtení selže, znamená e-mail bez přílohy, jen
 * s odkazem v textu. Jméno souboru je jeden řádek bez znaků, které poštovní klient nebo souborový systém nevezme.
 */
final readonly class EmailAttachments
{
    /**
     * Strop velikosti PDF v příloze (10 MB). SES bere celou zprávu do 40 MB a příloha v ní roste o třetinu (base64);
     * větší PDF odejde jen odkazem.
     */
    public const int MAX_BYTES = 10 * 1024 * 1024;

    /** Jméno souboru, když z modulu nezbude nic. */
    public const string FALLBACK_NAME = 'Příloha.pdf';

    private const string CONTENT_TYPE = 'application/pdf';

    public function __construct(private TemplateAttachments $templates) {}

    /** @return list<EmailAttachment> přílohy e-mailu se zprávou `$message`; bez přílohy prázdné */
    public function of(OutgoingMessage $message): array
    {
        try {
            $file = CompanyContext::run($message->companyId, function () use ($message): ?RenderedPdfFile {
                $stored = RoomMessage::query()->find($message->messageId);
                $module = $stored?->template === null ? null : $this->templates->find($stored->template);

                return $stored === null || $module === null ? null : $module->of($stored);
            });

            return $file === null ? [] : $this->read($file, $message->reference);
        } catch (Throwable $e) {
            report($e);

            return [];
        }
    }

    /** Jméno souboru v hlavičce: řídicí, formátovací a v souborech zakázané znaky (`/ \ : * ? " < > |`) jako mezera. */
    public static function fileName(string $name): string
    {
        $line = trim((string) preg_replace('/[\p{Cc}\p{Cf}\s\/\\\\:*?"<>|]+/u', ' ', $name));

        return $line === '' || str_starts_with($line, '.') ? self::FALLBACK_NAME : $line;
    }

    /** @return list<EmailAttachment> */
    private function read(RenderedPdfFile $file, string $reference): array
    {
        try {
            // O bajt víc než strop: tak se pozná větší soubor, aniž by se celý načetl do paměti.
            $content = stream_get_contents($file->stream, self::MAX_BYTES + 1);
        } finally {
            fclose($file->stream);
        }
        if ($content === false || $content === '') {
            return [];
        }
        if (strlen($content) > self::MAX_BYTES) {
            Log::warning('PDF je nad strop přílohy, e-mail odejde bez něj jen s odkazem.', ['reference' => $reference]);

            return [];
        }

        return [new EmailAttachment(self::fileName($file->name), self::CONTENT_TYPE, $content)];
    }
}
