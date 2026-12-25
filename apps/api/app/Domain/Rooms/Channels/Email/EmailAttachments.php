<?php

namespace App\Domain\Rooms\Channels\Email;

use App\Domain\Documents\Rendering\RenderedPdfFile;
use App\Domain\Email\EmailAttachment;
use App\Domain\Rooms\Channels\OutgoingMessage;
use App\Domain\Rooms\Outbound\TemplateAttachments\TemplateAttachment;
use App\Domain\Rooms\Outbound\TemplateAttachments\TemplateAttachments;
use App\Domain\Rooms\RoomMessage;
use App\Support\Tenancy\CompanyContext;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * Přílohy odchozího e-mailu (#2036): jediné místo, kde vznikají, pro každou zprávu, která odchází e-mailem. Přílohu dá
 * jen modul v registru {@see TemplateAttachments}: podle šablony zprávy (PDF odeslané nabídky), u zprávy bez šablony podle
 * druhu tvrzení, které nese (dokument, #2288). Zpráva bez modulu a „Píšu sám“ odejdou bez přílohy. Čte se při každém pokusu z uložené zprávy, takže „Poslat znovu?“ téže
 * zprávy přiloží totéž PDF.
 *
 * Příloha odeslání nikdy nezdrží (stejné pravidlo jako předmět, {@see EmailSubject}): PDF, které není (render čeká
 * nebo selhal), je větší než {@see self::MAX_BYTES}, nebo jehož čtení selže, znamená e-mail bez přílohy, jen
 * s odkazem v textu. Jméno souboru ({@see self::fileName()}) je jeden řádek bez znaků, které poštovní klient nebo
 * souborový systém nevezme, zkrácený jako předmět e-mailu ({@see EmailSubject::line()}), vždy s příponou `.pdf`.
 * Kdyby SES zprávu s přílohou přesto odmítl, odejde bez ní (`SesEmailSender`).
 */
final readonly class EmailAttachments
{
    /**
     * Strop velikosti PDF v příloze (10 MB). SES bere celou zprávu do 40 MB a příloha v ní roste o třetinu (base64);
     * větší PDF odejde jen odkazem.
     */
    public const int MAX_BYTES = 10 * 1024 * 1024;

    /** Základ jména souboru, když z modulu nezbude nic. */
    public const string FALLBACK_NAME = 'Příloha';

    /** Přípona, kterou jméno souboru má vždy (přílohou je jen PDF). */
    public const string EXTENSION = '.pdf';

    private const string CONTENT_TYPE = 'application/pdf';

    public function __construct(private TemplateAttachments $templates) {}

    /** @return list<EmailAttachment> přílohy e-mailu se zprávou `$message`; bez přílohy prázdné */
    public function of(OutgoingMessage $message): array
    {
        try {
            $file = CompanyContext::run($message->companyId, function () use ($message): ?RenderedPdfFile {
                $stored = RoomMessage::query()->find($message->messageId);

                return $stored === null ? null : $this->module($stored)?->of($stored);
            });

            return $file === null ? [] : $this->read(new RenderedPdfFile($file->stream, self::fileName($file->name)), $message->reference);
        } catch (Throwable $e) {
            report($e);

            return [];
        }
    }

    /**
     * Jméno souboru v hlavičce ze základu `$base` (bez přípony): v souborech zakázané znaky (`/ \ : * ? " < > |`) jako
     * mezera, tečky a mezery na krajích pryč (žádný skrytý soubor ani mezera před příponou), pak týž řádek a strop délky
     * jako předmět ({@see EmailSubject::line()}, nejvýš {@see EmailSubject::MAX_LENGTH} znaků, SES bere 255) a přípona
     * `$extension` (příloha PDF {@see self::EXTENSION}; obrázek v těle má svou, `EmailImages`).
     */
    public static function fileName(string $base, string $extension = self::EXTENSION): string
    {
        $base = trim((string) preg_replace('/[\p{Cc}\p{Cf}\s\/\\\\:*?"<>|]+/u', ' ', $base), ' .');

        return ($base === '' ? self::FALLBACK_NAME : EmailSubject::line($base)).$extension;
    }

    /** Modul přílohy zprávy: její šablony, bez šablony první tvrzení, jehož druh modul má. */
    private function module(RoomMessage $message): ?TemplateAttachment
    {
        $names = $message->template !== null ? [$message->template] : array_filter(array_column($message->claims ?? [], 'kind'), is_string(...));
        foreach ($names as $name) {
            $module = $this->templates->find($name);
            if ($module !== null) {
                return $module;
            }
        }

        return null;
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

        return [new EmailAttachment($file->name, self::CONTENT_TYPE, $content)];
    }
}
