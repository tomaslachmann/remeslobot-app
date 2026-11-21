<?php

namespace App\Domain\Proposals\Types\Notice\Enquiry;

use App\Domain\Actions\Rejection;
use App\Domain\Appointments\AppointmentJob;
use App\Domain\Jobs\Job;
use App\Domain\Proposals\Proposal;
use App\Domain\Proposals\Types\Notice\NoticeType;
use App\Domain\Proposals\Types\Question\DecisionTopic;
use App\Domain\Proposals\Types\Question\QuestionContents;

/**
 * Karta poptávky (CONTEXT: Karta poptávky, #1198; zakladatel 18. 11. 2026: „Jedna karta, doplňuje se (Recommended)“):
 * jedno oznámení na zakázku z rozhovoru ({@see NoticeType::JOB}) pod klíčem zakázky ({@see self::key()}), ne tahu, takže
 * po dalších zprávách zákazníka nepřibude druhá. Obsah se neukládá: výpis pro aplikaci k ní při každém čtení přidá fakta
 * ze záznamů zakázky a zápis poptávky, proto se karta doplňuje na místě.
 *
 * Karta termínu kartu poptávky zastupuje a nese totéž (princip jako u `QuestionContent::replacesHandoff()`): karta
 * s tématem termínu ({@see DecisionTopic::WORK_DATE}, CONTEXT: „Karta termínu má téma termínu“), která odkazuje na termín
 * zakázky. Rozhoduje modul obsahu karty (téma, termíny), jádro se podle druhu obsahu nevětví. Čte ve firmě z kontextu (RLS).
 */
final readonly class EnquiryCards
{
    private const string KEY = 'enquiry-card:';

    public function __construct(private QuestionContents $contents) {}

    /** Klíč karty poptávky zakázky `$jobId`: jedna za celý život zakázky, i po vyřízení nebo stažení. */
    public static function key(string $jobId): string
    {
        return self::KEY.strtolower($jobId);
    }

    /** Nadpis karty pro oznámení na telefonu; název zakázky je od zákazníka přes model, už očištěný při založení. */
    public static function heading(string $title): string
    {
        $title = trim($title);

        return $title === '' ? 'Nová poptávka.' : "Nová poptávka: {$title}";
    }

    /**
     * Ke které zakázce karta nese poptávku: karta poptávky ke své, karta termínu k zakázce svého prvního termínu.
     * Ostatní karty ve výsledku chybí. Nejvýš dva dotazy pro celý seznam.
     *
     * @param  list<Proposal>  $cards
     * @return array<string, Job> zakázka podle ID karty
     */
    public function jobsOf(array $cards): array
    {
        $enquiries = [];
        $appointments = [];
        foreach ($cards as $card) {
            $jobId = NoticeType::enquiryJobOf($card);
            $appointmentId = $jobId === null ? $this->appointmentOf($card) : null;
            if ($jobId !== null) {
                $enquiries[$card->id] = $jobId;
            } elseif ($appointmentId !== null) {
                $appointments[$card->id] = $appointmentId;
            }
        }
        $jobs = $enquiries === [] ? [] : Job::query()->whereIn('id', array_values(array_unique($enquiries)))->get()->keyBy('id')->all();
        $scheduled = AppointmentJob::ofAppointments(array_values(array_unique($appointments)));

        return array_filter([
            ...array_map(fn (string $jobId) => $jobs[$jobId] ?? null, $enquiries),
            ...array_map(fn (string $appointmentId) => $scheduled[$appointmentId] ?? null, $appointments),
        ]);
    }

    /** První termín karty termínu, malými písmeny; karta jiného tématu nebo s poškozeným obsahem žádný nemá. */
    private function appointmentOf(Proposal $card): ?string
    {
        $content = $this->contents->tryOf($card->payload);
        if ($content === null || $content->decisionTopic($card->payload) !== DecisionTopic::WORK_DATE) {
            return null;
        }

        try {
            $first = $content->appointmentIds($card->payload)[0] ?? null;
        } catch (Rejection) {
            return null;
        }

        return $first === null ? null : strtolower($first);
    }
}
