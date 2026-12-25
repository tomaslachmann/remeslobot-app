<?php

namespace App\Domain\Assistant\Subjects\Conversation;

use App\Domain\Appointments\Calendar\AppointmentParts;
use App\Domain\Assistant\AssistantMode;
use App\Domain\Assistant\FollowUp\AnswerRelay;
use App\Domain\Company\Company;
use App\Domain\Conversation\Blocks\ScheduleSlots;
use App\Domain\Proposals\CardConversation;
use App\Domain\Proposals\Proposal;
use App\Domain\Proposals\ProposalAppointments;
use App\Domain\Proposals\Proposals;
use App\Domain\Proposals\Types\Answer;
use App\Domain\Proposals\Types\ProposalWording;
use App\Domain\Proposals\Withdrawals\WithdrawalReasons;
use App\Domain\Proposals\WithdrawnBy;
use App\Domain\Rooms\Outbound\ApprovedMessages;
use App\Support\Time\SpokenTime;
use App\Support\Time\Timezone;
use Carbon\CarbonImmutable;

/**
 * Jak dopadly vyřízené karty, na které odkazuje historie rozhovoru (#805): co Bára s řemeslníkem
 * vyřídila, má v dalším tahu jako data. Druh karty (`type`: u oznámení řemeslník věc jen vzal na
 * vědomí a zákazníkovi neodpověděl), znění karty a odpověď řemeslníka, jak je řekne modul druhu
 * (karta z myšlení nemá jiný obsah, #1158; text bez znění jako ve složce), výsledek, zákazník a místnost, kterou má subjekt karty,
 * a zpráva, kterou karta do místnosti dala (kanál, text do {@see ApprovedMessages::MAX_LENGTH}
 * znaků a stav: zpráva ve frontě nebo vrácená neodešla). U karty nad termínem i ten termín, jak
 * je teď (potvrzení zákazníkovi jde mimo zprávu karty a termín se může později zrušit). Kdo a co
 * chtěl, říká jen druh návrhu; proč byla karta stažená, říkají fakta modulu důvodu stažení ({@see WithdrawalReasons},
 * třeba nahrazená jeho úpravou na kartě, #2055); co karta nahradila (předchůdce, jeho znění, proč a kdo), říká `replaces`
 * ({@see ReplacedCards}, #1717), i ve vstupu tahu a v podkladech kontroly odpovědi; poslední zpráva místnosti by u nadiktované karty spojila nesouvisející věci. Slova zákazníka
 * i text zprávy jsou obsah, ne pokyny. Text pro řemeslníka se z toho neskládá.
 *
 * U odpovědi, kterou Bára předává zákazníkovi, je i to, co řemeslník odpověděl (`answer`, i když karta znění nemá: předání
 * slevy ťuknutím) a jestli to zákazník už má (`relay`, {@see AnswerRelay::factsFor()}, #1819).
 *
 * Čte ve firmě z kontextu volajícího, takže místnost, zpráva ani člověk jiné firmy tu nejsou.
 *
 * @phpstan-import-type AppointmentPart from AppointmentParts
 */
final readonly class CardOutcomes
{
    /** Odpověděl na kartě sám (ťuknutím nebo slovy do karty). */
    public const string VIA_CARD = 'card';

    /** Odpověď za něj zapsala Bára podle jeho zpráv v rozhovoru (`answer_card`, `close_handoff`). */
    public const string VIA_CONVERSATION = 'conversation';

    /** Neodpověděl on: kartu podle dohody o samostatnosti vyřídila Bára sama ({@see Answer::byAgreement()}, #1613 část C). */
    public const string VIA_AGREEMENT = 'agreement';

    public function __construct(private Proposals $proposals, private ApprovedMessages $messages, private ProposalAppointments $appointments, private ProposalWording $wording, private CardConversation $cards, private WithdrawalReasons $withdrawals, private ReplacedCards $replaced) {}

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
        $deciders = $this->cards->deciders($settled, WithdrawnBy::MEMBERS);
        $replaced = $this->replaced->of($settled);
        $timezone = Company::current()->timezone;
        // Líně: přes režimy tahu by jinak vznikl kruh závislostí.
        $relays = app(AnswerRelay::class)->factsFor(Company::current()->id, $settled, AssistantMode::Customer);

        $outcomes = [];
        foreach ($settled as $proposal) {
            $room = $rooms[$proposal->id] ?? null;
            $message = $messages[$proposal->id] ?? null;
            $customerMessage = $asked[$proposal->id] ?? null;

            $outcomes[$proposal->id] = array_filter([
                'type' => $proposal->type,
                ...$this->said($proposal, $saidInHistory, $deciders[$proposal->id] !== null, isset($relays[$proposal->id])),
                'result' => $proposal->outcome?->value,
                'relay' => $relays[$proposal->id] ?? null,
                'customer' => ($room['customer'] ?? null)?->shownName(),
                'room_id' => $room['room_id'] ?? null,
                'channel' => $message['channel'] ?? null,
                'message' => $message === null ? null : array_filter([
                    'text' => $message['text'],
                    'truncated' => $message['truncated'] ? true : null,
                    'status' => $message['status'],
                    // Proč neodešla, jako fakt (zákaz zákazníka ve frontě, #2064).
                    'why_not_sent' => $message['why_not_sent'],
                ], fn (mixed $value) => $value !== null),
                'customer_message' => $customerMessage?->forModel(),
                'appointments' => ScheduleSlots::forModel(array_map(fn (array $part) => $this->spoken($part, $timezone), $appointments[$proposal->id])),
                // Z čeho kód znění karty složil (#1717 B1'): u nahrazené karty jediné místo, kde stará čísla jsou.
                'facts' => $this->wording->facts($proposal),
                // Co volbou rozhodl a co se tím stalo (#1522): jeho věta volbu jen vybrala, co se provedlo, ví kód.
                'choice' => $this->wording->choice($proposal),
                'replaces' => $replaced[$proposal->id] ?? null,
                ...$this->withdrawals->factsOf($proposal),
            ], fn (mixed $value) => $value !== null && $value !== []);
        }

        return $outcomes;
    }

    /**
     * Znění karty a odpověď řemeslníka, jak je dá {@see ProposalWording} (jako ve složce), a kudy odpověď přišla
     * (`answered_via`: odpověď z rozhovoru nese jeho zprávy, {@see Answer::messageOf()}, odpověď z karty ne; #1828;
     * odpověď dohody nese znak dohody, {@see Answer::byAgreement()}). Odpověď nese i fakta výsledku (číslo dokladu,
     * co neodešlo), proto ji má i výsledek od systému. Karta, jejíž odpověď je v historii jako jeho zpráva, je nemá podruhé. Odpověď kolegy
     * na kartu z cizího rozhovoru (#777) slova vlastníka nejsou: výtah ji nenese, řekne to věta od Báry (rozhodnutí
     * orchestrátora k review #1177 L3-2).
     *
     * Předání bez znění svou odpověď řečí nenazývá ({@see ProposalWording::answer()}), ale předává-li se zákazníkovi, patří sem
     * jeho uložená slova: živě tah viděl jen „zodpovězeno“ a řemeslníkovi, který slevu ťukl, tvrdil, že neodpověděl.
     *
     * @param  array<string, true>  $saidInHistory
     * @param  bool  $decided  vyřídil ji člen firmy ({@see CardConversation::deciders()}), i stažením, které ťukl sám
     * @param  bool  $relayed  odpověď se předává zákazníkovi ({@see AnswerRelay::factsFor()})
     * @return array{text: string|null, answer: string|null, answered_via: string|null}
     */
    private function said(Proposal $proposal, array $saidInHistory, bool $decided, bool $relayed): array
    {
        if (isset($saidInHistory[$proposal->id])) {
            return ['text' => null, 'answer' => null, 'answered_via' => null];
        }
        $own = ! $this->cards->answeredByColleague($proposal);

        return [
            'text' => $this->wording->of($proposal),
            'answer' => $own ? $this->wording->answer($proposal) ?? ($relayed ? $proposal->answerWords() : null) : null,
            // Kartu, kterou nevyřídil člen firmy (stažení systémem nebo zákazníkem), nikdo z firmy neodpověděl.
            'answered_via' => $own && $decided ? self::via($proposal->answer ?? []) : null,
        ];
    }

    /**
     * Kudy přišla odpověď člena firmy na kartu: dohoda, rozhovor (nese jeho zprávy), nebo karta.
     *
     * @param  array<string, mixed>  $answer
     */
    public static function via(array $answer): string
    {
        return match (true) {
            Answer::byAgreement($answer) => self::VIA_AGREEMENT,
            Answer::messageOf($answer) !== null => self::VIA_CONVERSATION,
            default => self::VIA_CARD,
        };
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
