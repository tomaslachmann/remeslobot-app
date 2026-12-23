<?php

namespace App\Domain\Rooms\Channels\Email;

use App\Domain\Actions\Actions;
use App\Domain\Actions\Actor;
use App\Domain\Assistant\Tools\CustomerJobs;
use App\Domain\Company\Company;
use App\Domain\Rooms\Channels\Email\Subject\Writer\SubjectWriter;
use App\Domain\Rooms\Channels\OutgoingMessage;
use App\Domain\Rooms\EmailThreads\EmailThread;
use App\Domain\Rooms\Outbound\Actions\RecordSubject;
use App\Domain\Rooms\Outbound\TemplateSubjects\TemplateSubjects;
use App\Domain\Rooms\RoomMessage;
use App\Domain\SpendingCap\ReducedMode\ReducedModeInEffect;
use App\Support\Tenancy\CompanyContext;
use Illuminate\Support\Facades\Config;
use Throwable;

/**
 * Předmět odchozího e-mailu (#2006, zakladatel 14. 12. 2026: „predmet ma byt predmet emailu“): jediné místo, kde vzniká,
 * pro každou zprávu, která odchází e-mailem (zpráva Báry, „Píšu sám“, šablona). Podle prvního, co platí:
 *
 * 1. předmět uložený u zprávy: další pokus odejde se stejným;
 * 2. šablona s vlastním předmětem ({@see TemplateSubjects}), bez modelu;
 * 3. odpověď na e-mail zákazníka: „Re: {jeho předmět}“ ({@see EmailThread::subject()}, #242; zakladatel 23. 12. 2026:
 *    „Ano, odpověď nese „Re: jeho předmět“ (Doporučeno)“), bez modelu, ať odpověď zůstane v jeho vlákně;
 * 4. shrnutí textu zprávy od modelu ({@see SubjectWriter}; ne v úsporném režimu), u každé zprávy znovu (zakladatel 14. 12.:
 *    „Vždy nový věcný předmět“), i u další zprávy v téže místnosti;
 * 5. bez modelu (zakladatel 14. 12.: „Zakázka, jinak název firmy“): název jediné otevřené zakázky příjemce
 *    ({@see CustomerJobs::open()}), jinak název firmy, jinak {@see self::FALLBACK}.
 *
 * Předmět se uloží u zprávy (`room_messages.subject`, akce {@see RecordSubject}) dřív, než e-mail odejde. Výjimka při tvorbě
 * nebo zápisu předmětu e-mail nezdrží: odejde s předmětem bez modelu. Hlavička je jeden řádek: řídicí a formátovací znaky
 * (zalomení, obrácení směru, nulová šířka) se změní na mezeru a délka má strop {@see self::MAX_LENGTH}.
 */
final readonly class EmailSubject
{
    /** Předmět, když nic jiného není. */
    public const string FALLBACK = 'Nová zpráva';

    /** Nejvyšší délka předmětu ve znacích: delší je v poštovním klientu useknutý. */
    public const int MAX_LENGTH = SubjectWriter::MAX_LENGTH;

    public function __construct(
        private TemplateSubjects $templates,
        private SubjectWriter $writer,
        private ReducedModeInEffect $reducedMode,
        private Actions $actions,
        private CustomerJobs $jobs,
    ) {}

    /** Předmět e-mailu se zprávou `$message`; uloží ho u zprávy, pokud ho ještě nemá. */
    public function of(OutgoingMessage $message): string
    {
        try {
            return $this->stored($message);
        } catch (Throwable $e) {
            report($e);

            return $this->withoutModel($message->companyId, $message->personId);
        }
    }

    /** Řádek hlavičky: bez řídicích a formátovacích znaků, nejvýš {@see self::MAX_LENGTH} znaků (na hranici znaku). */
    public static function line(string $text): string
    {
        $line = trim((string) preg_replace('/[\p{Cc}\p{Cf}\s]+/u', ' ', $text));
        if ($line === '') {
            return self::FALLBACK;
        }

        return mb_strlen($line) <= self::MAX_LENGTH ? $line : rtrim(mb_substr($line, 0, self::MAX_LENGTH - 1)).'…';
    }

    private function stored(OutgoingMessage $message): string
    {
        $stored = CompanyContext::run($message->companyId, fn () => RoomMessage::query()->find($message->messageId));
        if ($stored === null) {
            return self::FALLBACK;
        }
        if ($stored->subject !== null) {
            return $stored->subject;
        }
        $subject = self::line($this->compose($stored, $message->personId));

        // Kdo ho uloží první, platí (souběžné odeslání, zámek v akci); neuložený předmět e-mail nezdrží. Bez klíče
        // idempotence: přehrání s jiným předmětem by skončilo konfliktem klíče.
        $saved = $this->actions->run(Actor::system($message->companyId), new RecordSubject($stored->id, $subject));

        return is_string($saved->data['subject'] ?? null) ? $saved->data['subject'] : $subject;
    }

    private function compose(RoomMessage $message, ?string $personId): string
    {
        $template = $message->template === null ? null : $this->templates->find($message->template);
        if ($template !== null) {
            return CompanyContext::run($message->company_id, fn (): string => $template->of($message));
        }

        return EmailThread::of($message->company_id, $message->id)?->subject()
            ?? $this->written($message)
            ?? $this->fallback($message->company_id, $personId);
    }

    /** Předmět od modelu z uloženého textu (odkaz jen jako zástupné místo, ne adresa s tokenem). */
    private function written(RoomMessage $message): ?string
    {
        if (! Config::boolean('email.subject.write') || $this->reducedMode->for($message->company_id)) {
            return null;
        }

        return $this->writer->write($message->company_id, $message->body);
    }

    /** Předmět bez modelu po výjimce; když selže i ten, {@see self::FALLBACK}. */
    private function withoutModel(string $companyId, ?string $personId): string
    {
        try {
            return self::line($this->fallback($companyId, $personId));
        } catch (Throwable $e) {
            report($e);

            return self::FALLBACK;
        }
    }

    /** Bez modelu: název jediné otevřené zakázky příjemce (víc zakázek by mohlo mást), jinak název firmy. */
    private function fallback(string $companyId, ?string $personId): string
    {
        return CompanyContext::run($companyId, function () use ($personId): string {
            $jobs = $this->jobs->open($personId);

            return count($jobs) === 1 ? $jobs[0]['title'] : Company::current()->name;
        });
    }
}
