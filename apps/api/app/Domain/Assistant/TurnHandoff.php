<?php

namespace App\Domain\Assistant;

use App\Domain\Actions\Actor;
use App\Domain\Assistant\Handoff\DoneWrites\DoneWrites;
use App\Domain\Assistant\Internal\TurnJournal;
use App\Domain\Assistant\Subjects\TopicCards;
use App\Domain\Assistant\Subjects\TurnSubjects;
use App\Domain\Proposals\Actions\RaisedProposal;
use App\Domain\Proposals\Actions\RaiseProposal;
use App\Domain\Proposals\Proposal;
use App\Domain\Proposals\Proposals;
use App\Domain\Proposals\TurnKey;
use App\Domain\Proposals\Types\Question\Contents\Handoff\HandoffContent;
use App\Domain\Proposals\Types\Question\DecisionTopic;
use App\Domain\Proposals\Types\Question\QuestionType;
use App\Support\Tenancy\CompanyContext;

/**
 * Předání řemeslníkovi (CONTEXT: Předání; #31): co parťák sám nezvládl, dostane řemeslník jako
 * otázku s obsahem předání do subjektu, za parťáka. Obsah jsou jen odkazy (rozsah vstupů,
 * čekající nástroje) a kód důvodu, žádný text. Jediné místo, které předání skládá.
 *
 * Předání po neúspěšném tahu nese i to, co tah stihl ({@see DoneWrites}, #1726): věty o provedených zápisech
 * a odkazy na karty, které čekají. Čtecí nástroje se nevypisují a prázdné pole se nepíše.
 *
 * Každé předání má vlastní klíč a vznikne nejvýš jednou. Když pod klíčem už předání je (založil
 * ho dřívější pokus, třeba s jiným důvodem), bere se jako hotové: řemeslník už ví a druhé
 * předání by klíč odmítl.
 */
final readonly class TurnHandoff
{
    /** Pole tématu, která dělají z předání jinou věc, když se liší od čekající karty ({@see waiting()}). */
    private const array SAID = ['requested_discount_bp', 'quote_id', 'quote_revision_id'];

    public function __construct(
        private Proposals $proposals,
        private TopicCards $cards,
        private TurnSubjects $subjects,
        private TurnJournal $journal,
        private DoneWrites $done,
    ) {}

    /**
     * Předání z tahu (klíč `turn:{turn_id}:handoff`). Vrátí ID návrhu. `$topic` jsou pole z tvrzení
     * `handoff` (#629): o čem má řemeslník rozhodnout; záloha je nemá.
     *
     * @param  list<array{reply_seq: int, tool_index: int, tool_name: string}>  $pendingTools
     * @param  array<string, mixed>  $topic
     */
    public function ask(AssistantTurn $turn, FallbackReason $reason, bool $customerNotified, array $pendingTools, array $topic = []): string
    {
        $key = TurnKey::handoff($turn->id);
        $proposalId = $this->existing($turn->companyId, $key)
            ?? $this->raise($turn, $key, [...$this->refs($turn, $reason, $pendingTools, $customerNotified), ...$topic]);

        if (! $this->journal->steps($turn)->hasProposal($proposalId)) {
            $this->journal->recordProposal($turn, $proposalId);
        }

        return $proposalId;
    }

    /**
     * Karta, která k rozhodnutí z tvrzení `handoff` (#629) v místnosti už čeká na řemeslníka; `null`, když
     * nečeká. Jedno rozhodnutí je jedna karta (#1181): ke klíčovanému tématu ({@see DecisionTopic}) se počítá
     * jakákoli čekající karta téhož tématu ({@see TopicCards}), i karta termínu z podržení nebo otázka
     * z `ask_tradesman`, takže řemeslník nedostane druhou kartu k termínu ani ke slevě. Předání `other` se
     * shoduje jen s předáním `other`: „jiné“ není jedno rozhodnutí (#399), opakované předání ale ano.
     * Rozlišuje se jen podle polí tvrzení, jazyk kód nečte (ADR 0041). Předání tohoto tahu (jeho klíč) se
     * nepočítá: to je obnova, ne zákazník, který se ptá znovu.
     *
     * Nová částka, kterou zákazník řekl, musí k řemeslníkovi dojít (#629): když řetěz začal předáním s jinou
     * částkou, založí se nová karta; `null` žádnou novou částku nepřináší. Shoda slevy se bere z předání na
     * začátku řetězu nahrazení (#221): když zákazník slevu změnil a Bára to vepsala do nástupce (text kód
     * nečte), nové tvrzení se změněnou částkou založí novou kartu (rozhodnutí orchestrátora v review #1107:
     * okraj, nechat). Otázka bez částky (karta z `ask_tradesman`) se jako jiná částka nebere.
     *
     * Totéž platí pro nabídku (`quote_id`, #634): jiná nabídka než u čekajícího předání je jiná věc a založí
     * novou kartu; `null` žádnou nabídku nepřináší (rozhodnutí orchestrátora v review #1354). Stejně verze nabídky
     * (`quote_revision_id`, #64): volby slevy z jiné verze jsou jiné peníze, nová verze založí novou kartu.
     *
     * @param  array<string, mixed>  $topic
     */
    public function waiting(AssistantTurn $turn, array $topic): ?string
    {
        $kind = $topic['topic_kind'] ?? null;
        $keyed = self::keyed($topic);

        return $this->cards->first($turn, TurnKey::handoff($turn->id), function (Proposal $card, Proposal $origin, ?string $cardTopic) use ($kind, $keyed, $topic): bool {
            $payload = $origin->payload;
            $handoff = self::isHandoff($payload);
            if ($handoff && self::saysElse($payload, $topic)) {
                return false;
            }

            return ($keyed !== null && $cardTopic === $keyed) || ($handoff && ($payload['topic_kind'] ?? null) === $kind);
        })?->id;
    }

    /**
     * Je předání `$answered` táž žádost jako `$topic` z tvrzení `handoff` (#1819)? Ptá se na to volající u předání, na které
     * řemeslník už odpověděl. Přísnější než {@see waiting()}: vyřízená karta novou věc nepokryje, takže musí sedět téma
     * s klíčem ({@see DecisionTopic}) i údaje žádosti (`SAID`) a aspoň jeden v tvrzení být musí. Samotné téma nestačí:
     * jiná sleva, jiná nabídka nebo její nová verze je nová věc. Jazyk kód nečte (ADR 0041).
     *
     * @param  array<string, mixed>  $topic
     */
    public static function asksSame(Proposal $answered, array $topic): bool
    {
        $payload = $answered->payload;
        $keyed = self::keyed($topic);

        return self::isHandoff($payload) && $keyed !== null && self::keyed($payload) === $keyed
            && self::said($topic) !== [] && ! self::saysElse($payload, $topic);
    }

    /** @param  array<string, mixed>  $payload */
    private static function isHandoff(array $payload): bool
    {
        return ($payload['kind'] ?? null) === HandoffContent::NAME;
    }

    /** @param  array<string, mixed>  $topic */
    private static function keyed(array $topic): ?string
    {
        return DecisionTopic::of($topic);
    }

    /**
     * Nese tvrzení jiný údaj žádosti než předání `$payload`? `null` v tvrzení nic nového nepřináší.
     *
     * @param  array<string, mixed>  $payload
     * @param  array<string, mixed>  $topic
     */
    private static function saysElse(array $payload, array $topic): bool
    {
        return array_any(self::said($topic), fn (mixed $value, string $field): bool => ($payload[$field] ?? null) !== $value);
    }

    /**
     * @param  array<string, mixed>  $topic
     * @return array<string, mixed>
     */
    private static function said(array $topic): array
    {
        return array_filter(array_intersect_key($topic, array_flip(self::SAID)), fn (mixed $value): bool => $value !== null);
    }

    /**
     * Druh otázky k tématu předání, kterou tah zajistil mimo tah a která ještě nevznikla (srážka po podržení
     * ve stejném tahu), nebo `null` ({@see TopicCards::securedInTurn()}). Druhá karta k témuž rozhodnutí nevznikne.
     *
     * @param  array<string, mixed>  $topic
     */
    public function securedInTurn(AssistantTurn $turn, array $topic): ?string
    {
        $keyed = self::keyed($topic);

        return $keyed === null ? null : $this->cards->securedInTurn($turn, $keyed);
    }

    /**
     * Poslední pojistka, když plné předání tahu založit nejde: důvod, rozsah vstupů a přehled hotového z tahu
     * ({@see DoneWrites}, bez něj, když ho nejde přečíst), pod vlastním klíčem (`turn:{turn_id}:handoff:last-resort`),
     * bez kroku tahu.
     */
    public function lastResort(AssistantTurn $turn, FallbackReason $reason): string
    {
        $key = TurnKey::lastResort($turn->id);

        return $this->existing($turn->companyId, $key) ?? $this->raise($turn, $key, $this->refs($turn, $reason, [], false));
    }

    /** Dostal už řemeslník k tahu předání (plné nebo poslední pojistku)? */
    public function exists(AssistantTurn $turn): bool
    {
        return $this->existing($turn->companyId, TurnKey::handoff($turn->id)) !== null
            || $this->existing($turn->companyId, TurnKey::lastResort($turn->id)) !== null;
    }

    private function existing(string $companyId, string $key): ?string
    {
        $id = CompanyContext::run($companyId, fn () => Proposal::query()->where('idempotency_key', $key)->value('id'));

        return is_string($id) ? $id : null;
    }

    /**
     * @param  array<string, mixed>  $handoff
     */
    private function raise(AssistantTurn $turn, string $key, array $handoff): string
    {
        $subject = $this->subjects->proposalSubjectOf($turn);
        $result = $this->proposals->raise(Actor::assistant($turn->companyId), new RaiseProposal(
            type: QuestionType::NAME,
            subjectType: $subject->type,
            subjectId: $subject->id,
            payload: ['kind' => HandoffContent::NAME, ...$handoff],
            idempotencyKey: $key,
            turnId: $turn->id,
            agentVersion: $turn->agentVersion,
        ));

        return RaisedProposal::require($result, "Předání řemeslníkovi ({$key})");
    }

    /**
     * Odkazy předání. Obsah předání vstup ze zprávy vyžaduje (`HandoffContent`), tah z podnětů ho
     * nemá a sem nedojde: myšlení odpověď nedluží (`WatcherMode::answered()`), takže jeho záloha
     * ani poslední pojistka předání nezaloží. `lastInput()` tu ne, výjimka v záloze by nechala tah bez konce.
     *
     * @param  list<array{reply_seq: int, tool_index: int, tool_name: string}>  $pendingTools
     * @return array<string, mixed>
     */
    private function refs(AssistantTurn $turn, FallbackReason $reason, array $pendingTools, bool $customerNotified): array
    {
        return [
            'reason' => $reason->value,
            'after_input_id' => $turn->afterInputId,
            'last_input_id' => $turn->lastInputId,
            'pending_tools' => $pendingTools,
            'customer_notified' => $customerNotified,
            ...$this->done->fields($turn),
        ];
    }
}
