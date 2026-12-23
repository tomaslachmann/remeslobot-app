<?php

namespace App\Domain\Email\Inbound\Attachments;

use App\Domain\Actions\Actor;
use App\Domain\Email\Inbound\InboundEmail;
use App\Domain\Files\FileRejected;
use App\Domain\Files\Files;
use App\Support\Tenancy\CompanyContext;
use Illuminate\Database\Query\JoinClause;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use RuntimeException;

/**
 * Přílohy příchozího e-mailu (#242) jdou jedinou cestou: jako příchozí soubor zprávy přes úložiště souborů
 * ({@see Files::storeIncoming()}). Tím projdou výčtem povolených typů a velikostí (typ se pozná z obsahu, ne z toho,
 * co tvrdí odesílatel) a čekají na kontrolu virů; dokud není soubor čistý, nikdo ho nepřečte a mezi soubory zakázky
 * není. Jinou cestou, třeba rovnou k zakázce nebo člověku, se příloha od cizího odesílatele neuloží.
 *
 * Opakované doručení téhož e-mailu nic nezdvojí a doplní, co chybí: obsah, který zpráva už má, se přeskočí, ostatní
 * přílohy se uloží; stejný obsah u téže zprávy je vždy týž soubor a táž příloha. Příloha,
 * kterou úložiště odmítne (nepovolený typ, příliš velká), se vynechá a zpráva zůstane; do logu jde jen kód důvodu.
 * Jen během noční údržby kontroly virů má poskytovatel doručení zopakovat: zpráva už v místnosti je a opakování
 * přílohy doplní. Důvod nepřijetí je kód (data), ne větev podle formátu: které formáty úložiště bere, ví jen ono.
 */
final readonly class InboundAttachments
{
    /** Nejvíc příloh z jednoho e-mailu; další se vynechají. */
    public const int MAX_PER_EMAIL = 10;

    /** Kód důvodu u přílohy nad {@see self::MAX_PER_EMAIL}; ostatní důvody jsou kódy úložiště ({@see FileRejected}). */
    public const string OVER_LIMIT = 'over_attachment_limit';

    /** Soubor patří zprávě zákazníka (typ subjektu souborů). */
    private const string SUBJECT = 'message';

    public function __construct(private Files $files) {}

    /**
     * Uloží přílohy e-mailu ke zprávě `$messageId` firmy `$companyId` a řekne, jak dopadly.
     *
     * @param  array<string, string>  $trace  kontext logu bez osobních údajů
     * @return array{same_content: int, rejected: list<string>}|null kolik příloh mělo stejný obsah jako jiná v témže
     *                                                               e-mailu a kódy důvodů nepřijatých; `null`, když některá čeká na konec údržby a poskytovatel má e-mail doručit znovu
     */
    public function store(string $companyId, string $messageId, InboundEmail $email, array $trace): ?array
    {
        $present = CompanyContext::run($companyId, fn (): array => self::present($messageId));
        $taken = array_slice($email->attachments, 0, self::MAX_PER_EMAIL);
        $rejected = array_fill(0, count($email->attachments) - count($taken), self::OVER_LIMIT);
        if ($rejected !== []) {
            Log::warning('Příchozí e-mail má víc příloh, než se přijímá; další se vynechaly.', [...$trace, 'attachments' => count($email->attachments)]);
        }
        // Stejný obsah je u zprávy jeden soubor a jedna příloha, ať ho e-mail nese kolikrát chce.
        $contents = array_unique(array_map(fn (string $content): string => hash('sha256', $content), $taken));
        $actor = Actor::system($companyId);
        $complete = true;
        foreach ($contents as $index => $hash) {
            // Obsah, který zpráva už má, opakované doručení neukládá znovu: ani další záznamy příkazů.
            if (in_array($hash, $present, true)) {
                continue;
            }
            $stream = self::stream($taken[$index]);
            try {
                $fileId = $this->files->storeIncoming($actor, $stream, self::SUBJECT, $messageId, InboundAttachmentRetention::NAME);
                $this->files->attach($actor, $messageId, $fileId);
            } catch (FileRejected $rejection) {
                // Údržba není odmítnutí: příloha se uloží při opakovaném doručení.
                if ($rejection->reasonCode === FileRejected::MAINTENANCE) {
                    $complete = false;
                } else {
                    $rejected[] = $rejection->reasonCode;
                }
                Log::warning('Příloha příchozího e-mailu se nepřijala.', [...$trace, 'code' => $rejection->reasonCode]);
            } finally {
                fclose($stream);
            }
        }

        return $complete ? ['same_content' => count($taken) - count($contents), 'rejected' => $rejected] : null;
    }

    /**
     * Otisky obsahů, které zpráva už má přiložené: uloženého obsahu i originálu, ze kterého vznikl převodem (#1961).
     *
     * @return list<string>
     */
    private static function present(string $messageId): array
    {
        $rows = DB::table('attachments')
            ->join('files', fn (JoinClause $join) => $join->on('files.id', '=', 'attachments.file_id')->on('files.company_id', '=', 'attachments.company_id'))
            ->join('file_objects', fn (JoinClause $join) => $join->on('file_objects.id', '=', 'files.object_id')->on('file_objects.company_id', '=', 'files.company_id'))
            ->where('attachments.message_id', $messageId)->get(['file_objects.sha256', 'files.original_sha256']);

        return array_values(array_filter([...$rows->pluck('sha256')->all(), ...$rows->pluck('original_sha256')->all()], is_string(...)));
    }

    /** @return resource */
    private static function stream(string $content): mixed
    {
        $stream = fopen('php://temp', 'w+b');
        if ($stream === false) {
            throw new RuntimeException('Dočasný stream nelze vytvořit.');
        }
        fwrite($stream, $content);
        rewind($stream);

        return $stream;
    }
}
