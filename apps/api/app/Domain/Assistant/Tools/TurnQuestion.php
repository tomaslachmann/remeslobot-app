<?php

namespace App\Domain\Assistant\Tools;

use App\Domain\Actions\Result;
use App\Domain\Ai\ToolCall;
use App\Domain\Assistant\AssistantTurn;
use App\Domain\Assistant\Internal\TurnJournal;
use App\Domain\Assistant\Modes\TurnModes;
use App\Domain\Assistant\Outcome\ToolCards;
use App\Domain\Assistant\Subjects\PendingQuestions;
use App\Domain\Assistant\Subjects\TurnSubjects;
use App\Domain\Proposals\Actions\RaiseProposal;
use App\Domain\Proposals\Informing\About;
use App\Domain\Proposals\Listing;
use App\Domain\Proposals\PendingProposals;
use App\Domain\Proposals\Proposal;
use App\Domain\Proposals\Proposals;
use App\Domain\Proposals\Subjects\SubjectRef;
use App\Domain\Proposals\TurnKey;
use App\Domain\Proposals\Types\Notice\NoticeType;
use App\Domain\Proposals\Types\Question\QuestionContent;
use App\Domain\Proposals\Types\Question\QuestionContents;
use App\Domain\Proposals\Types\Question\QuestionType;
use App\Domain\Push\SendPush;
use App\Support\Tenancy\CompanyContext;

/**
 * Otázka řemeslníkovi z volání nástroje (#345, návrh §1.4): jediné místo, kde nástroj tahu
 * otázku položí (`ask_tradesman`, `ask_for_decision`, `relay_customer_note` podle G3). Subjekt dává tah, nikdy
 * argument modelu; u nahrazení je to subjekt předchůdce, a jen ze subjektů spojených se subjektem tahu (#619).
 * Návrh nese klíč, tah a volání, takže obnovený tah druhou otázku nepoloží.
 * Kolik otázek tah položí, kód neomezuje (#345 Q1): každé volání je vlastní otázka.
 *
 * Opakování téže otázky ale zastaví kód, ne model (#226): otázka se zněním ({@see QuestionContent::spokenQuestion()})
 * nese klíč skupiny z otisku subjektu, druhu a přesného textu ({@see self::groupKey()}). Dokud otázka pod ním
 * čeká, další stejná se odmítne a model dostane ID čekající otázky ({@see self::ALREADY_PENDING}); jiná otázka
 * k témuž subjektu projde. Nástupce při nahrazení dostane klíč podle svého znění a subjektu předchůdce.
 *
 * Co se ptá, určuje obsah z parametru (`kind` a pole modulu obsahu {@see QuestionContent}, který
 * ho ověří): nový druh otázky je nový modul obsahu, ne kopie tohoto kódu.
 */
final readonly class TurnQuestion
{
    /** Text oznámení řemeslníkovi; místnost nese subjekt návrhu, poslední zprávu tahu `customer_input_id` (#856). */
    public const string CUSTOMER_BACK = 'Znovu píše zákazník.';

    /** Pro model, když stejná otázka už čeká (#226); `%s` je ID čekající otázky. */
    public const string ALREADY_PENDING = 'Stejná otázka už u řemeslníka čeká (id %s), znovu ji nepokládej: odpověď zatím nemáš.';

    /** Rada k {@see self::ALREADY_PENDING} jen v režimu, který čekající otázky vidí a smí na ně odkázat. */
    public const string WAITING_FOR_HINT = ' Když se zákazník jen ptá na stav, odkaž na ni přes ask_tradesman s waiting_for.';

    public function __construct(
        private Proposals $proposals,
        private PendingProposals $pendingProposals,
        private TurnSubjects $subjects,
        private QuestionContents $contents,
        private TurnJournal $journal,
        private PendingQuestions $pending,
        private TurnNotice $notice,
        private TurnModes $modes,
    ) {}

    /**
     * Položí otázku s obsahem `$content`; model dostane `$asked`, nebo důvod, proč nešla položit.
     * Nástroj, který v témž volání provede i jinou akci (podržení termínu), dá otázce vlastní klíč
     * odvozený z klíče volání (`$key`, {@see TurnKey::question()}).
     *
     * @param  array<string, mixed>  $content
     */
    public function ask(ToolCall $call, ToolRun $run, array $content, string $asked, ?string $key = null, ?string $replaces = null): ToolOutcome
    {
        $subject = $this->subjects->proposalSubjectOf($run->turn);
        if ($replaces === null) {
            $groupKey = $this->groupKey($subject, $content);

            return $this->outcome($run, $this->proposals->raise($run->actor(), $run->proposal($call, QuestionType::NAME, $subject, $content, About::card(), $key, groupKey: $groupKey)), $asked);
        }

        $predecessor = strtolower($replaces);
        if (CompanyContext::run($run->turn->companyId, fn () => $this->pending->refusesReplacing($run->turn, $subject, $predecessor))) {
            return ToolOutcome::error('Tuhle otázku nahradit nejde (nemá replaceable), čeká dál. Jestli zákazník přinesl něco nového, polož to jako další otázku.');
        }

        $holder = CompanyContext::run($run->turn->companyId, fn () => $this->pending->holderOf($subject, $predecessor));
        $groupKey = $this->groupKey($holder, $content);

        return $this->outcome($run, $this->proposals->supersede($run->actor(), $predecessor, $run->proposal($call, QuestionType::NAME, $holder, $content, About::card(), $key, groupKey: $groupKey)), $asked);
    }

    /**
     * Výsledek nástroje z položení otázky. Odmítnutí, na která model reaguje jinak než novou otázkou, mají
     * vlastní text pro model; text v akci Proposals je pro člověka (#226).
     */
    private function outcome(ToolRun $run, Result $result, string $asked): ToolOutcome
    {
        return match ($result->rejectionCode('')) {
            'already_decided' => ToolOutcome::fromAction($result, 'Otázka už je vyřízená. Ptej se jen na novou informaci nebo změnu.'),
            RaiseProposal::ALREADY_PENDING => $this->alreadyPending($run, $result),
            default => ToolOutcome::ofProposal($result, $asked, 'Otázku nešlo položit'),
        };
    }

    /** Odkaz `waiting_for` radí jen režimu, který čekající otázky vidí (stejná podmínka jako v `ask_tradesman`). */
    private function alreadyPending(ToolRun $run, Result $result): ToolOutcome
    {
        $hint = $this->modes->of($run->turn->mode)->seesPendingQuestions() ? self::WAITING_FOR_HINT : '';

        return ToolOutcome::fromAction($result, sprintf(self::ALREADY_PENDING, RaiseProposal::pendingId($result) ?? '?').$hint);
    }

    /**
     * Klíč skupiny otázky ({@see RaiseProposal::groupKey()}). Obsah bez znění (termín, kolize) klíč nemá a pojistka
     * ho nehlídá.
     *
     * @param  array<string, mixed>  $content
     */
    private function groupKey(SubjectRef $subject, array $content): ?string
    {
        $text = $this->contents->tryOf($content)?->spokenQuestion($content);

        return $text === null ? null : RaiseProposal::groupKey(QuestionType::NAME, $subject, $text);
    }

    /**
     * Zákazník se ptá na otázku, která už čeká: žádná nová nevznikne. Nesouvisející dotaz z téže
     * zprávy může model přehlédnout a jazyk kód nečte (ADR 0041), proto řemeslník dostane oznámení
     * {@see self::CUSTOMER_BACK}; jen u otázky, kterou položil tento tah, ne: tu právě dostal. Odkázat jde na jakoukoli čekající otázku, i tu, kterou
     * tah nahradit nesmí. Model dostane `$known`, nebo chybu, když otázka nečeká.
     */
    public function waiting(ToolCall $call, ToolRun $run, string $id, string $known): ToolOutcome
    {
        $turn = $run->turn;
        $subject = $this->subjects->proposalSubjectOf($turn);
        $question = CompanyContext::run($turn->companyId, fn () => $this->pending->find($subject, strtolower($id)));
        $kind = $question?->payload['kind'] ?? null;
        if ($question === null || ! is_string($kind)) {
            return ToolOutcome::error('Tato otázka už nečeká nebo nepatří k této místnosti.');
        }

        // Otázku z tohoto tahu (nástupce nahrazeného předání, #221) řemeslník právě dostal: oznámení by byl šum.
        return $question->turn_id === $turn->id
            ? new ToolOutcome($known, cards: new ToolCards(pendingQuestion: $kind))
            : $this->customerBack($call, $run, $question, $known);
    }

    /**
     * Otázku `$question` řemeslník už má a zákazník se k ní ozval znovu: žádná nová otázka, jen oznámení
     * {@see self::CUSTOMER_BACK}. Pro otázku, která čeká ({@see self::waiting()}), i pro zodpovězenou, jejíž zpráva
     * zákazníkovi čeká na schválení (#1819).
     */
    public function customerBack(ToolCall $call, ToolRun $run, Proposal $question, string $known): ToolOutcome
    {
        $kind = $question->payload['kind'] ?? null;
        $notice = $this->noticeCustomerBack($call, $run, $this->subjects->proposalSubjectOf($run->turn));

        return new ToolOutcome($known, proposalId: $notice, cards: new ToolCards(pendingQuestion: is_string($kind) ? $kind : null));
    }

    /**
     * Oznámení k místnosti; `room_id` návrhu vede aplikaci na zprávy. Dokud je předchozí
     * novější než {@see Listing::CUSTOMER_BACK_HOURS} hodin (oznámení se nepotvrzuje), další nevznikne: o místnosti už ví
     * a nový stav na to netřeba; viditelné je oznámení déle ({@see Listing::NOTICE_DAYS} dní).
     *
     * Oznámení dorazí na telefon pushem ({@see SendPush}, #245). Deduplikace zůstává:
     * čerstvé oznámení už na telefonu je, takže další dotaz žádné nové oznámení, a tedy ani push, nevytvoří;
     * zákazník přitom dostane šablonu předání a řemeslník o novém dotazu nic nového neví (vědomě ponecháno, #245).
     * Karta čerstvého oznámení ukazuje zprávu, která ho vyvolala, ne nejnovější (#856); oznámení se nepřepisuje.
     */
    private function noticeCustomerBack(ToolCall $call, ToolRun $run, SubjectRef $subject): ?string
    {
        $unread = CompanyContext::run($run->turn->companyId, fn () => array_filter(
            $this->pendingProposals->ofMerged($subject, NoticeType::NAME),
            fn (Proposal $notice) => ($notice->payload['text'] ?? null) === self::CUSTOMER_BACK && $notice->created_at >= Listing::customerBackSince(),
        ));

        return $unread !== [] ? null : $this->notice->tell($call, $run, self::CUSTOMER_BACK, 'Zprávu řemeslníkovi o návratu zákazníka', About::noArea(), $subject, $run->turn->lastInputId);
    }

    /**
     * Položil už tah řemeslníkovi z volání nástroje otázku, která nahrazuje předání? Rozhoduje modul
     * obsahu ({@see QuestionContent::replacesHandoff()}), ne druh (#345 Q2). Počítají se otázky
     * z volání tahu i otázky, které volání zajistilo mimo tah a které ještě nemusí existovat
     * (návrh řešení srážky z myšlení, `ToolOutcome::$cards->pendingQuestion`). Otázka z dřívějšího
     * tahu se počítá jen při výslovném odkazu na čekání v aktuálním tahu, ať má obsah jakýkoli:
     * to, co zákazník chtěl dřív, u řemeslníka už je a nové pokryje oznámení z {@see self::waiting()}.
     * Obsah, který registr nezná, předání nenahradí (fail-closed).
     */
    public function askedIn(AssistantTurn $turn): bool
    {
        if ($this->askedQuestions($turn) !== []) {
            return true;
        }

        foreach ($this->journal->steps($turn)->pendingQuestions() as $kind) {
            if ($this->contents->find($kind) !== null) {
                return true;
            }
        }

        return false;
    }

    /**
     * Co tah řemeslníkovi doopravdy položil, jako fakta pro kontrolu odpovědi (rozhodnutí manažera
     * k #626), se stejným kritériem jako {@see askedIn()}: poznámka zákazníka předání nenahrazuje, takže
     * sem její věta nepatří. Všechno v podobě, jakou smí tah znát ({@see PendingQuestions::view()}), bez
     * příznaku `replaceable` a bez možností: ty by v kontrole mohly podepřít cenu nebo termín. K té, kterou tah sám položil a text nemá,
     * znění, na co se tah ptal, jak ho říká modul obsahu ({@see QuestionContent::plainQuestion()}, #1179, #1235: bez pokynu pro Báru), aby kontrola
     * poznala, k jaké věci otázka je; nic dalšího nedokládá. Krok nese jen druh odkazu, proto
     * čekající otázky toho druhu; každá je u řemeslníka doopravdy, takže opora je pravdivá. Otázka, která
     * ještě nevznikla (návrh řešení srážky z myšlení), je prázdný obsah: čeká, co přesně, tah neví.
     *
     * @return list<array<string, mixed>>
     */
    public function askedContents(AssistantTurn $turn): array
    {
        $asked = CompanyContext::run($turn->companyId, fn () => $this->pending->view($turn, $this->askedQuestions($turn)));
        $subject = $this->subjects->proposalSubjectOf($turn);
        $kinds = array_filter($this->journal->steps($turn)->pendingQuestions(), fn (string $kind) => $this->contents->find($kind) !== null);

        foreach (array_unique($kinds) as $kind) {
            $waiting = CompanyContext::run($turn->companyId, fn () => $this->pending->ofKind($turn, $subject, $kind));
            $asked = [...$asked, ...($waiting === [] ? [[]] : $waiting)];
        }

        // Jen otázky položené tímto tahem: znění otázky odjinud tah znát nesmí (zakladatel: „Text jen z tahů zákazníka“).
        $payloads = CompanyContext::run($turn->companyId, fn () => Proposal::query()->whereIn('id', array_column($asked, 'id'))->where('turn_id', $turn->id)->get(['id', 'payload'])->mapWithKeys(fn (Proposal $question) => [$question->id => $question->payload])->all());

        return $this->described($asked, $payloads);
    }

    /**
     * Obsah podkladu `tradesman_question` z otázek v podobě, jakou smí tah znát ({@see PendingQuestions::view()}):
     * `id`, čas a text, když ho tah vidí; k otázce bez textu, jejíž obsah `$payloads` tah číst smí, znění pro člověka
     * (`question`, {@see self::asking()}). Jedno složení pro každého, kdo kontrole říká, na co se Bára řemeslníka
     * zeptala: otázky tahu ({@see self::askedContents()}) i otázky myšlení z dřívějška (#1281, review #1350 L2).
     * Příznak nahrazení je pokyn pro tah (#221), kontrole nic nedokládá.
     *
     * @param  list<array<string, mixed>>  $viewed
     * @param  array<string, array<string, mixed>>  $payloads  obsah otázek podle ID, které tah smí číst
     * @return list<array<string, mixed>>
     */
    public function described(array $viewed, array $payloads): array
    {
        return array_map(fn (array $question) => [...array_diff_key($question, ['replaceable' => true]), ...$this->asking($question, $payloads)], $viewed);
    }

    /**
     * Na co se otázka, kterou tah sám položil, ptá, když její text nevidí; obsah, který registr nezná, znění nemá.
     *
     * @param  array<string, mixed>  $question
     * @param  array<string, array<string, mixed>>  $payloads
     * @return array{question?: string}
     */
    private function asking(array $question, array $payloads): array
    {
        $payload = isset($question['text']) || ! is_string($question['id'] ?? null) ? null : ($payloads[$question['id']] ?? null);
        $asked = $payload === null ? null : $this->contents->tryOf($payload)?->plainQuestion($payload);

        return $asked === null ? [] : ['question' => $asked];
    }

    /**
     * Otázky, které tah položil z volání nástroje a které nahrazují předání (rozhoduje modul obsahu).
     * Obsah, který registr nezná, se nepočítá (fail-closed).
     *
     * @return list<Proposal>
     */
    private function askedQuestions(AssistantTurn $turn): array
    {
        $questions = CompanyContext::run($turn->companyId, fn () => Proposal::query()
            ->where('turn_id', $turn->id)->where('type', QuestionType::NAME)->whereNotNull('tool_call_id')->orderBy('created_at')->orderBy('id')->get()->all());

        return array_values(array_filter($questions, fn (Proposal $question): bool => $this->contents->tryOf($question->payload)?->replacesHandoff() === true));
    }
}
