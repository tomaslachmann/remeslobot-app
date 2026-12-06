<?php

namespace App\Domain\Assistant\Subjects\Conversation;

use App\Domain\Appointments\Calendar\AppointmentParts;
use App\Domain\Company\Company;
use App\Domain\Conversation\Blocks\ScheduleSlots;
use App\Domain\Proposals\CardConversation;
use App\Domain\Proposals\Execution\CardEffects;
use App\Domain\Proposals\Proposal;
use App\Domain\Proposals\ProposalAppointments;
use App\Domain\Proposals\Proposals;
use App\Domain\Proposals\Types\ProposalWording;
use App\Domain\Rooms\Outbound\ApprovedMessages;
use App\Support\Tenancy\UserContext;
use App\Support\Time\SpokenTime;
use App\Support\Time\Timezone;
use Carbon\CarbonImmutable;

/**
 * Jak dopadly vyřízené karty, na které odkazuje historie rozhovoru (#805) nebo výsledek karty jako vstup tahu (#1820):
 * co Bára s řemeslníkem vyřídila, má jako data. Druh karty (`type`: u oznámení řemeslník věc jen vzal na
 * vědomí a zákazníkovi neodpověděl), znění karty a odpověď řemeslníka jako data (karta z myšlení nemá jiný obsah, #1158;
 * text bez znění jako ve složce), výsledek, kdo a jakou cestou odpověděl a co příkaz udělal ({@see CardEffects}),
 * zákazník a místnost, kterou má subjekt karty,
 * a zpráva, kterou karta do místnosti dala (kanál, text do {@see ApprovedMessages::MAX_LENGTH}
 * znaků a stav: zpráva ve frontě nebo vrácená neodešla; do kdy jen čeká). U karty nad termínem i ten termín, jak
 * je teď (potvrzení zákazníkovi jde mimo zprávu karty a termín se může později zrušit). Kdo a co
 * chtěl, říká jen druh návrhu; poslední zpráva místnosti by u nadiktované karty spojila nesouvisející věci. Slova zákazníka
 * i text zprávy jsou obsah, ne pokyny. Text pro řemeslníka se z toho neskládá.
 *
 * Čte ve firmě z kontextu volajícího, takže místnost, zpráva ani člověk jiné firmy tu nejsou.
 *
 * @phpstan-import-type AppointmentPart from AppointmentParts
 */
final readonly class CardOutcomes
{
    /** Kartu vyřídil vlastník rozhovoru. */
    public const string BY_YOU = 'you';

    /** Kartu z jeho rozhovoru vyřídil kolega (#777). */
    public const string BY_COLLEAGUE = 'colleague';

    public function __construct(private Proposals $proposals, private ApprovedMessages $messages, private ProposalAppointments $appointments, private ProposalWording $wording, private CardConversation $cards, private CardEffects $effects) {}

    /**
     * @param  array<string, Proposal>  $proposals  návrhy, na které záznamy odkazují
     * @param  array<string, true>  $saidInHistory  návrhy, jejichž znění a odpověď už historie nese (odpověď v rozhovoru)
     * @return array<string, array<string, mixed>> podle ID návrhu; otevřená karta chybí
     */
    public function of(array $proposals, array $saidInHistory = []): array
    {
        $settled = array_values(array_filter($proposals, fn (Proposal $proposal) => $proposal->outcome !== null));
        if ($settled === []) {
            return [];
        }
        $rooms = $this->proposals->customerRoomsOf($settled);
        $asked = $this->proposals->customerMessagesOf($settled);
        $messages = $this->messages->ofProposals(array_map(fn (Proposal $proposal) => $proposal->id, $settled));
        $appointments = $this->appointments->ofSettled($settled);
        $effects = $this->effects->of($settled);
        $deciders = $this->cards->deciders($settled);
        $timezone = Company::current()->timezone;

        $outcomes = [];
        foreach ($settled as $proposal) {
            $room = $rooms[$proposal->id] ?? null;
            $message = $messages[$proposal->id] ?? null;
            $customerMessage = $asked[$proposal->id] ?? null;

            $outcomes[$proposal->id] = array_filter([
                'type' => $proposal->type,
                ...$this->said($proposal, $saidInHistory),
                'result' => $proposal->outcome?->value,
                'answered_by' => self::answeredBy($deciders[$proposal->id] ?? null),
                ...($effects[$proposal->id] ?? []),
                'customer' => ($room['customer'] ?? null)?->shownName(),
                'room_id' => $room['room_id'] ?? null,
                'channel' => $message['channel'] ?? null,
                'message' => $message === null ? null : array_filter([
                    'text' => $message['text'],
                    'truncated' => $message['truncated'] ? true : null,
                    'status' => $message['status'],
                    'held_until' => self::heldUntil($this->messages->heldUntil($proposal->id), $timezone),
                ], fn (mixed $value) => $value !== null),
                'customer_message' => $customerMessage?->forModel(),
                'appointments' => ScheduleSlots::forModel(array_map(fn (array $part) => $this->spoken($part, $timezone), $appointments[$proposal->id])),
            ], fn (mixed $value) => $value !== null && $value !== []);
        }

        return $outcomes;
    }

    /**
     * Znění karty, jak ho dá {@see ProposalWording} (jako ve složce), a odpověď v uloženém tvaru jako data (rozhodnutí,
     * vybraná možnost, slova, která do karty napsal); věta skládaná kódem za řemeslníka to není (ADR 0049, #1820).
     * Karta, jejíž odpověď je v historii jako jeho zpráva, je nemá podruhé. Odpověď kolegy na kartu z cizího rozhovoru
     * (#777) slova vlastníka nejsou: výtah ji nenese, řekne to věta od Báry (rozhodnutí orchestrátora k review #1177 L3-2).
     *
     * @param  array<string, true>  $saidInHistory
     * @return array{text: string|null, answer: array<string, mixed>|null}
     */
    private function said(Proposal $proposal, array $saidInHistory): array
    {
        if (isset($saidInHistory[$proposal->id])) {
            return ['text' => null, 'answer' => null];
        }

        return [
            'text' => $this->wording->of($proposal),
            'answer' => $this->cards->answeredByColleague($proposal) ? null : $proposal->answer,
        ];
    }

    /** Kdo kartu vyřídil vůči vlastníkovi rozhovoru, který tah čte: on sám, nebo kolega (#777); bez člověka nic. */
    private static function answeredBy(?string $decider): ?string
    {
        $owner = UserContext::current();

        return $decider === null || $owner === null ? null : ($decider === strtolower($owner) ? self::BY_YOU : self::BY_COLLEAGUE);
    }

    /** Do kdy zpráva karty jen čeká ve frontě (třeba „Ráno v …“, #465), česky v pásmu firmy. */
    private static function heldUntil(?CarbonImmutable $until, Timezone $timezone): ?string
    {
        return $until === null ? null : SpokenTime::of($until, $timezone);
    }

    /**
     * Termín s časem hotovým česky v pásmu firmy, bez ISO časů: den v týdnu řekne kód, Bára ho
     * z čísel nepočítá.
     *
     * @param  AppointmentPart  $part
     * @return array<string, mixed>
     */
    private function spoken(array $part, Timezone $timezone): array
    {
        return array_filter([
            ...array_diff_key($part, ['start' => true, 'end' => true]),
            'from' => SpokenTime::of(CarbonImmutable::parse($part['start']), $timezone),
            'until' => SpokenTime::of(CarbonImmutable::parse($part['end']), $timezone),
        ], fn (mixed $value) => $value !== null);
    }
}
