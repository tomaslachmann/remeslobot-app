<?php

namespace App\Domain\Rooms\Channels\Email;

use App\Domain\Actions\Actions;
use App\Domain\Actions\Actor;
use App\Domain\Company\Company;
use App\Domain\Jobs\Job;
use App\Domain\Rooms\Channels\Email\Subject\Writer\SubjectWriter;
use App\Domain\Rooms\Channels\OutgoingMessage;
use App\Domain\Rooms\Outbound\Actions\RecordSubject;
use App\Domain\Rooms\Outbound\TemplateSubjects\TemplateSubjects;
use App\Domain\Rooms\RoomMessage;
use App\Domain\SpendingCap\ReducedMode\ReducedModeInEffect;
use App\Support\Tenancy\CompanyContext;
use Illuminate\Support\Facades\Config;

/**
 * Předmět odchozího e-mailu (#2006, zakladatel 14. 12. 2026: „predmet ma byt predmet emailu“): jediné místo, kde vzniká,
 * pro každou zprávu, která odchází e-mailem (zpráva Báry, „Píšu sám“, šablona). Podle prvního, co platí:
 *
 * 1. předmět uložený u zprávy: další pokus odejde se stejným;
 * 2. šablona s vlastním předmětem ({@see TemplateSubjects}), bez modelu;
 * 3. „Re: {poslední předmět místnosti}“, když už místností nějaký e-mail odešel, bez modelu;
 * 4. shrnutí textu zprávy od modelu ({@see SubjectWriter}; ne v úsporném režimu);
 * 5. bez modelu: název jediné zakázky příjemce, jinak název firmy, jinak {@see self::FALLBACK}.
 *
 * Předmět se uloží u zprávy (`room_messages.subject`, akce {@see RecordSubject}) dřív, než e-mail odejde. Hlavička je jeden řádek: řídicí
 * a formátovací znaky (zalomení, obrácení směru, nulová šířka) se změní na mezeru a délka má strop {@see self::MAX_LENGTH}.
 *
 * TODO(#242): odpověď na příchozí e-mail navazuje jeho předmětem a vláknem (Message-ID, Reply-To).
 */
final readonly class EmailSubject
{
    /** Předmět, když nic jiného není. */
    public const string FALLBACK = 'Nová zpráva';

    /** Nejvyšší délka předmětu ve znacích: delší je v poštovním klientu useknutý. */
    public const int MAX_LENGTH = SubjectWriter::MAX_LENGTH;

    /** Předpona odpovědi v téže místnosti. */
    public const string REPLY_PREFIX = 'Re: ';

    public function __construct(
        private TemplateSubjects $templates,
        private SubjectWriter $writer,
        private ReducedModeInEffect $reducedMode,
        private Actions $actions,
    ) {}

    /** Předmět e-mailu se zprávou `$message`; uloží ho u zprávy, pokud ho ještě nemá. */
    public function of(OutgoingMessage $message): string
    {
        $stored = CompanyContext::run($message->companyId, fn () => RoomMessage::query()->find($message->messageId));
        if ($stored === null) {
            return self::FALLBACK;
        }
        if ($stored->subject !== null) {
            return $stored->subject;
        }
        $subject = self::line($this->compose($stored, $message->personId));

        // Kdo ho uloží první, platí (souběžné odeslání); neuložený předmět e-mail nezdrží.
        $saved = $this->actions->run(Actor::system($message->companyId), new RecordSubject($stored->id, $subject), "outbound:{$stored->id}:subject");

        return is_string($saved->data['subject'] ?? null) ? $saved->data['subject'] : $subject;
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

    private function compose(RoomMessage $message, ?string $personId): string
    {
        $template = $message->template === null ? null : $this->templates->find($message->template);
        if ($template !== null) {
            return CompanyContext::run($message->company_id, fn (): string => $template->of($message));
        }

        return $this->reply($message)
            ?? $this->written($message)
            ?? $this->fallback($message->company_id, $personId);
    }

    /** „Re: …“ posledního předmětu místnosti; `null`, když místností ještě žádný e-mail neodešel. */
    private function reply(RoomMessage $message): ?string
    {
        $last = CompanyContext::run($message->company_id, fn () => RoomMessage::query()
            ->where('room_id', $message->room_id)
            ->whereKeyNot($message->id)
            ->whereNotNull('subject')
            ->orderByDesc('created_at')
            ->orderByDesc('id')
            ->value('subject'));
        if (! is_string($last)) {
            return null;
        }

        return str_starts_with($last, self::REPLY_PREFIX) ? $last : self::REPLY_PREFIX.$last;
    }

    /** Předmět od modelu z uloženého textu (odkaz jen jako zástupné místo, ne adresa s tokenem). */
    private function written(RoomMessage $message): ?string
    {
        if (! Config::boolean('email.subject.write') || $this->reducedMode->for($message->company_id)) {
            return null;
        }

        return $this->writer->write($message->company_id, $message->body);
    }

    /** Bez modelu: název jediné zakázky příjemce (víc zakázek by mohlo mást), jinak název firmy. */
    private function fallback(string $companyId, ?string $personId): string
    {
        return CompanyContext::run($companyId, function () use ($personId): string {
            $titles = $personId === null ? [] : Job::query()->where('customer_person_id', $personId)->limit(2)->pluck('title')->all();

            return count($titles) === 1 && is_string($titles[0]) ? $titles[0] : Company::current()->name;
        });
    }
}
