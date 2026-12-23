<?php

namespace App\Domain\Assistant\Context\Dossier\OpenItems\Proposals;

use App\Domain\Actions\Rejection;
use App\Domain\Appointments\Appointment;
use App\Domain\Assistant\Context\Dossier\Dossier;
use App\Domain\Assistant\Context\Dossier\OpenItems\OpenItemSource;
use App\Domain\Assistant\Subjects\TopicCards;
use App\Domain\Company\Company;
use App\Domain\Proposals\Commands\CarriesMessageText;
use App\Domain\Proposals\PendingProposals;
use App\Domain\Proposals\Proposal;
use App\Domain\Proposals\TurnOrigins;
use App\Domain\Proposals\Types\CarriesCustomerWords;
use App\Domain\Proposals\Types\ProposalTypes;
use App\Domain\Proposals\Types\ProposalWording;
use App\Support\Time\IsoTimeRange;
use Carbon\CarbonImmutable;

/**
 * Co Bára řemeslníkovi k subjektu navrhla a on ještě nerozhodl (CONTEXT: Návrh), nejdéle čekající
 * první, i ze spojených míst ({@see PendingProposals::ofMerged()}). Nese i jejich znění, jak ho Bára napsala
 * ({@see ProposalWording}); slova zákazníka bez obalu ne (#1158, review #1177 S1-2): karta, jejíž obsah jsou slova
 * zákazníka (poznámka od zákazníka), je nese zvlášť jako `customer_words` ({@see CarriesCustomerWords}, #1995), ať
 * Hlídač ví, o co jde, a nečeká naslepo na řemeslníka. Karta, která po souhlasu pošle zákazníkovi zprávu, nese její
 * znění zvlášť jako `message_if_approved` ({@see CarriesMessageText}, #1978), zkrácené jako ostatní texty složky
 * ({@see Dossier::shortened()}): věta nad kartou ho neopakuje, a Bára přesto ví, co zákazníkovi po souhlasu odejde.
 *
 * Složka zakázky ukáže i otázku na platbu, která čeká u místnosti jejího zákazníka ({@see TopicCards::ofCustomer()}, #1522).
 *
 * Každá karta nese zakázku (`job_id`: zakázka jejího termínu, u karty nad zakázkou ta zakázka) a téma
 * rozhodnutí (`topic`, {@see TopicCards::topicOf()}), pokud je má (#1200): Hlídač tak pozná, že na tu věc už
 * karta čeká, a neptá se na ni znovu. Kód jen vybírá pole, o čem karta je, nečte z jejího znění.
 *
 * Každá karta říká, jestli ji Hlídač založil sám v myšlení (`yours`, #1171; všechny karty jedním dotazem,
 * {@see TurnOrigins::thinkingAmong()}): jen takovou smí vzít zpátky, ostatní nechá řemeslníkovi a dá mu vědět
 * oznámením. Pozná to z pole, ne hádáním.
 */
final readonly class ProposalItems implements OpenItemSource
{
    public const string NAME = 'waiting_for_tradesman';

    public function __construct(private PendingProposals $pending, private ProposalTypes $types, private ProposalWording $wording, private TopicCards $topics, private TurnOrigins $origins) {}

    public function name(): string
    {
        return self::NAME;
    }

    public function of(array $focus, CarbonImmutable $now, int $limit): array
    {
        $subject = $focus['proposal_subject'];
        if ($subject === null) {
            return [];
        }
        $pending = array_merge($this->topics->ofCustomer($subject), ...array_map(fn (string $type) => $this->pending->ofMerged($subject, $type), $this->types->names()));
        usort($pending, fn (Proposal $a, Proposal $b) => [$a->created_at, $a->id] <=> [$b->created_at, $b->id]);
        $timezone = Company::current()->timezone;

        $shown = array_slice($pending, 0, $limit);
        $jobs = $this->jobsOf($shown, $subject->type, $focus['job_id']);
        $yours = $this->origins->thinkingAmong(array_values(array_filter(array_map(fn (Proposal $proposal) => $proposal->turn_id, $shown))));

        return array_map(fn (Proposal $proposal) => [
            'id' => $proposal->id,
            'type' => $proposal->type,
            'waiting_since' => IsoTimeRange::instantIn($proposal->created_at ?? $now, $timezone),
            'yours' => $proposal->turn_id !== null && in_array(strtolower($proposal->turn_id), $yours, true),
            ...(($text = $this->wording->of($proposal)) !== null ? ['text' => $text] : []),
            ...(($words = $this->customerWords($proposal)) !== null ? ['customer_words' => $words] : []),
            ...(($message = $this->messageText($proposal)) !== null ? Dossier::shortened('message_if_approved', $message) : []),
            ...(($jobId = $jobs[$proposal->id]) !== null ? ['job_id' => $jobId] : []),
            ...(($topic = $this->topics->topicOf($proposal)) !== null ? ['topic' => $topic] : []),
        ], $shown);
    }

    /** Slova zákazníka na kartě, když je její druh nese ({@see CarriesCustomerWords}); jinak nic. */
    private function customerWords(Proposal $proposal): ?string
    {
        $type = $this->types->find($proposal->type);

        return $type instanceof CarriesCustomerWords ? $type->customerWords($proposal->payload) : null;
    }

    /** Znění zprávy zákazníkovi, když ho druh karty nese ({@see CarriesMessageText}); jinak nic. */
    private function messageText(Proposal $proposal): ?string
    {
        $type = $this->types->find($proposal->type);

        return $type instanceof CarriesMessageText ? $type->messageText($proposal->payload) : null;
    }

    /**
     * Zakázka karet jedním dotazem: zakázka prvního termínu, na který karta odkazuje, jinak zakázka subjektu; karta
     * z místnosti zákazníka ve složce zakázky (`$subjectType` je jiný) k té zakázce patřit nemusí, takže ji nenese.
     *
     * @param  list<Proposal>  $proposals
     * @return array<string, string|null> podle ID karty
     */
    private function jobsOf(array $proposals, string $subjectType, ?string $subjectJob): array
    {
        $first = $own = [];
        foreach ($proposals as $proposal) {
            $own[$proposal->id] = $proposal->subject_type === $subjectType ? $subjectJob : null;
            try {
                $first[$proposal->id] = ($this->types->find($proposal->type)?->appointmentIds($proposal) ?? [])[0] ?? null;
            } catch (Rejection) {
                // Poškozený uložený obsah složku neshodí, karta jen zakázku nemá.
                $first[$proposal->id] = null;
            }
        }
        $ids = array_values(array_unique(array_filter($first)));
        /** @var array<string, string> $jobOf */
        $jobOf = $ids === [] ? [] : Appointment::query()->whereIn('id', $ids)->pluck('job_id', 'id')->all();

        $jobs = [];
        foreach ($first as $id => $appointment) {
            $jobs[$id] = $appointment === null ? $own[$id] : ($jobOf[strtolower($appointment)] ?? $own[$id]);
        }

        return $jobs;
    }
}
