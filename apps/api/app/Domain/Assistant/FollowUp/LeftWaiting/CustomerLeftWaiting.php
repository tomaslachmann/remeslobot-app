<?php

namespace App\Domain\Assistant\FollowUp\LeftWaiting;

use App\Domain\Actions\Actor;
use App\Domain\Actions\Rejection;
use App\Domain\Appointments\Appointment;
use App\Domain\Appointments\EndReason;
use App\Domain\Appointments\Templates\AppointmentTime;
use App\Domain\Assistant\Context\Dossier\Dossier;
use App\Domain\Assistant\FollowUp\CustomerFollowUp;
use App\Domain\Assistant\FollowUp\LeftWaiting\OriginalStands\OriginalStandsTemplate;
use App\Domain\Assistant\Replies\HandoffTemplate;
use App\Domain\Assistant\Replies\Waiting\WaitingForTradesman;
use App\Domain\Calendar\AppointmentState;
use App\Domain\Company\Company;
use App\Domain\Events\Consumer;
use App\Domain\Events\StartFrom;
use App\Domain\Events\StoredEvent;
use App\Domain\Proposals\Events\ProposalSettled;
use App\Domain\Proposals\Proposal;
use App\Domain\Proposals\RelayedAnswers;
use App\Domain\Proposals\TurnKey;
use App\Domain\Proposals\Types\CustomerLeftWaitingType;
use App\Domain\Proposals\Types\ProposalType;
use App\Domain\Proposals\Types\ProposalTypes;
use App\Domain\Rooms\InitiatedBy;
use App\Domain\Rooms\Outbound\CustomerOutbox;
use App\Domain\Rooms\Outbound\Templates\MessageTemplates;
use App\Domain\Rooms\RoomMessage;
use Illuminate\Support\Facades\Log;

/**
 * Bára zákazníkovi v tahu slíbila odpověď (karta s odpovědí, „ověřím to a ozvu se“, #630) nebo termín
 * (podržení, #345), a řemeslník to po vyřízení karty nedal: zákazník dostane šablonu „ozve se vám sám“
 * ({@see PrincipalWillReplyTemplate}; #1072, #1073). Kdy zákazník zůstal čekat, říká druh návrhu
 * ({@see CustomerLeftWaitingType}); podle druhu se tu nevětví. Jen karty z tahu `customer`: karty z tahu
 * řemeslníka a karty bez tahu nic zákazníkovi neslíbily.
 *
 * Karta, která skončila u žádosti o přesun domluveného termínu (#1605), jejíž původní termín pořád platí, pošle místo
 * „ozve se vám sám“ šablonu {@see OriginalStandsTemplate} s časem původního termínu (review #1779, S2): kterou šablonu,
 * rozhodnou data termínů karty ({@see ProposalType::appointmentIds()}), ne druh karty. Stejně po přesunu, který řemeslník
 * nepotvrdil do lhůty (`expired`): kartu pak stáhne `StaleQuestions`, omluvu s jinými časy přesun nedostane
 * (`ReleasedAppointment`) a zákazník by se jinak nedozvěděl nic. Když původní termín mezitím zrušili, jde „ozve se vám sám“.
 *
 * Zákazník teď nepsal, takže zprávu zahajuje parťák (`initiated_by = assistant`) jako potvrzení termínu
 * (#673): tiché hodiny, strop i přeověření platí a v noci počká na ráno (zakladatel 14. 11. 2026: „Počkat na
 * ráno (Recommended)“). Jde do místnosti, kde je zákazník teď, kanálem jeho poslední zprávy. Klíč je z ID
 * návrhu, takže opakované zpracování druhou zprávu nepošle. Když ji odchozí zprávy hned odmítnou, Bára to
 * řekne řemeslníkovi ({@see UnsentWillReply}). Zákazník, který v tahu karty dostal šablonu předání, ji
 * nedostane ({@see self::handedOver()}).
 *
 * Myšlení Hlídače z podnětu nad `proposal.settled` ({@see ProposalSettled}) šablonu vidí: složka subjektu
 * (vrstva 5, {@see Dossier}) ukáže odeslanou zprávu i to, že ji zahájila Bára, takže zákazníkovi po
 * zamítnuté kartě nepíše znovu, jako by nic nedostal.
 *
 * TODO(#1047): karta z hovoru (`phone`) šablonu nepošle, tah hovoru za zákazníka nemluví ({@see RelayedAnswers::fromCustomerTurn()}).
 *
 * Začíná od nasazení: starším vyřízeným kartám šablona nepatří.
 */
final readonly class CustomerLeftWaiting implements Consumer
{
    public function __construct(
        private ProposalTypes $types,
        private CustomerFollowUp $followUps,
        private RelayedAnswers $relayed,
        private CustomerOutbox $outbox,
        private MessageTemplates $templates,
        private UnsentWillReply $unsent,
        private WaitingForTradesman $waiting,
    ) {}

    public function name(): string
    {
        return 'assistant.customer_left_waiting';
    }

    public function startsAt(): StartFrom
    {
        return StartFrom::Now;
    }

    public function handle(StoredEvent $event): void
    {
        if (! $event->is(ProposalSettled::class)) {
            return;
        }
        $proposal = Proposal::query()->find($event->aggregateId);
        // Kartu vymazaného člověka (#296) stáhl nebo zavřel výmaz: zákazníkovi se nepíše a řemeslník ho oslovit nemá.
        $room = $proposal !== null && ! $proposal->erased() && $this->leftWaiting($proposal) ? $this->followUps->room($proposal) : null;

        if ($proposal === null || $room === null || $this->handedOver($proposal, $room)) {
            return;
        }
        $key = self::key($proposal->id);

        // Text skládá persona a zastupovaný člen (#1061): zprávu pod klíčem znovu neposílá, i kdyby vyšla jinak.
        if ($this->outbox->hasMessage([$key])) {
            return;
        }
        // S platným původním termínem odmítnutého nebo vypršelého přesunu jeho čas, jinak „ozve se vám sám“.
        $type = $this->types->find($proposal->type);
        $original = $type === null ? null : $this->standingOriginal($type, $proposal, EndReason::Declined, EndReason::Expired);
        $message = $original === null
            ? $this->templates->render(PrincipalWillReplyTemplate::NAME)
            : $this->templates->render(OriginalStandsTemplate::NAME, AppointmentTime::in(Company::current()->timezone, $original->startsAt()));
        $sent = $this->outbox->send(Actor::assistant($event->companyId), $room, $message, InitiatedBy::Assistant, null, $key, jobId: $original?->job_id);

        if (! $sent->ok()) {
            Log::warning('Odchozí zprávy odmítly šablonu „ozve se vám sám“, řemeslník dostane zprávu.', ['proposal_id' => $proposal->id, 'code' => $sent->data['code'] ?? null, 'reason' => $sent->reason]);
            $this->unsent->tell($event->companyId, $proposal, $room);
        }
    }

    /** Klíč šablony ke kartě `$proposalId`: jedna zpráva na kartu. */
    public static function key(string $proposalId): string
    {
        return "proposal:{$proposalId}:principal_will_reply";
    }

    /**
     * Dostal zákazník v tahu, ze kterého karta je, šablonu předání (v režimu „mluvím jen já“ k odpovědi na
     * kartě, #1071, nebo jako zálohu tahu)? Pak už ví, že se mu řemeslník ozve sám, stejně jako po stažení
     * Bárou. Rozhoduje, co opravdu odešlo, ne dnešní režim: řemeslník ho mohl mezitím přepnout (rozhodnutí
     * orchestrátora 15. 11. 2026, upřesněné po review #1098 na celý tah). Vrácená, stažená nebo nedoručená
     * šablona předání se nepočítá ({@see RoomMessage::keptTemplate()}). Stejně tak zákazník, kterému tah karty nic neposlal,
     * protože mu šablonu předání ušetřil: po slibu z dřívějška v místnosti `$room` pořád čeká a řemeslník se neozval
     * ({@see WaitingForTradesman::withholds()}, #1182). Slibem je každá šablona, která se neopakuje: šablona předání
     * i potvrzení přijetí (#227). Zákazník s potvrzením přijetí, u kterého čeká jiná karta, proto po vyřízení karty
     * „ozve se vám sám“ nedostane, slib už má („Ticho je OK“). Tah, který mu poslal „ověřím a ozvu se“, slíbil
     * odpověď, ta šablona přijde. Karta, která nahradila starší, počítá i tahy celého řetězu
     * ({@see self::sentInChain()}): slib z tahu předchůdce platí i pro ni (#1990). Čte ve firmě z kontextu konzumenta.
     */
    private function handedOver(Proposal $proposal, string $room): bool
    {
        // Nástupce nese slib předchůdců (#1990, review #2041 B1): nahrazená karta odpovědi už zákazníkovi „ozve se“ slíbila.
        if (self::sentInChain($proposal, HandoffTemplate::NAME)) {
            return true;
        }
        foreach (self::chainTurns($proposal) as $turn) {
            if (RoomMessage::kept()->where('idempotency_key', 'like', TurnKey::ofTurn($turn).'%')->doesntExist() && $this->waiting->withholds($room, HandoffTemplate::NAME, $turn)) {
                return true;
            }
        }

        return false;
    }

    /**
     * Slib v řetězu nahrazení (#1990): odešla šablona `$template` v tahu karty `$card` nebo kterékoli karty, kterou nahradila
     * ({@see Proposal::predecessor()})? Nástupce je táž věc, co zákazník k řetězu dostal, platí pro celý řetěz. Jediná
     * definice pro šablonu předání po vyřízení karty (tady, review #2041 B1) i pro šablonu k odpovědi na
     * kartě, která nástupce založila (`CustomerDelivery`: „ověřím a ozvu se“ nejvýš jednou, živá zkouška #2041 N1).
     * Rozhoduje, co v tazích karet opravdu odešlo ({@see RoomMessage::keptTemplate()}), text se nečte.
     */
    public static function sentInChain(Proposal $card, string $template): bool
    {
        foreach (self::chainTurns($card) as $turn) {
            if (RoomMessage::keptTemplate($template)->where('idempotency_key', 'like', TurnKey::ofTurn($turn).'%')->exists()) {
                return true;
            }
        }

        return false;
    }

    /** @return list<string> tahy karty `$card` a všech karet, které nahradila, od nejnovější */
    private static function chainTurns(Proposal $card): array
    {
        for ($turns = [], $link = $card; $link !== null; $link = $link->predecessor()) {
            $turns[] = (string) $link->turn_id;
        }

        return $turns;
    }

    /**
     * Nechalo vyřízení zákazníka čekat a slíbila mu to Bára v tahu se zákazníkem? Čeká i zákazník, jehož přesun z karty
     * vypršel a původní termín platí ({@see self::standingOriginal()}).
     */
    private function leftWaiting(Proposal $proposal): bool
    {
        $type = $this->types->find($proposal->type);

        return $type instanceof CustomerLeftWaitingType
            && ($type->leavesCustomerWaiting($proposal) || $this->standingOriginal($type, $proposal, EndReason::Expired) !== null)
            && $this->relayed->fromCustomerTurn($proposal);
    }

    /**
     * Původní domluvený termín, který platí dál, když termín karty byl žádostí o přesun a skončil z důvodu `$reasons`
     * (odmítnutý, nepotvrzený do lhůty). Jinak `null`, i když původní mezitím zrušili nebo čeká na jiný přesun. Obsah karty,
     * který dnešní tvar nepřečte, termín nemá: zákazník dostane „ozve se vám sám“ jako dřív.
     */
    private function standingOriginal(ProposalType $type, Proposal $proposal, EndReason ...$reasons): ?Appointment
    {
        try {
            $ids = $type->appointmentIds($proposal);
        } catch (Rejection) {
            return null;
        }
        $reschedules = Appointment::query()->whereIn('id', $ids)->whereNotNull('replaces_appointment_id')
            ->where('state', AppointmentState::Released->value)->get();
        foreach ($reschedules as $reschedule) {
            $original = in_array($reschedule->end_reason, $reasons, true) ? Appointment::query()->find($reschedule->replaces_appointment_id) : null;
            if ($original?->standsAgreed() === true) {
                return $original;
            }
        }

        return null;
    }
}
