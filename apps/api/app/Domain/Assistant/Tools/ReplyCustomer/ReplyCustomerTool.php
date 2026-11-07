<?php

namespace App\Domain\Assistant\Tools\ReplyCustomer;

use App\Domain\Actions\Ceiling\VerdictCeiling;
use App\Domain\Actions\Risk\Free\Free;
use App\Domain\Ai\Schemas\StrictSchema;
use App\Domain\Ai\Tool;
use App\Domain\Ai\ToolCall;
use App\Domain\Assistant\AssistantMode;
use App\Domain\Assistant\AssistantTurn;
use App\Domain\Assistant\Decisions\GateDecisions;
use App\Domain\Assistant\Gate\Claims\ClaimsStep;
use App\Domain\Assistant\Internal\TurnJournal;
use App\Domain\Assistant\Modes\TurnMode;
use App\Domain\Assistant\Tools\Deferral;
use App\Domain\Assistant\Tools\ReplyCustomer\Check\ClaimCheck;
use App\Domain\Assistant\Tools\ReplyCustomer\Claims\ClaimKind;
use App\Domain\Assistant\Tools\ReplyCustomer\Claims\ClaimKinds;
use App\Domain\Assistant\Tools\ToolOutcome;
use App\Domain\Assistant\Tools\ToolRun;
use App\Domain\Assistant\Tools\TurnQuestion;
use App\Domain\Assistant\Tools\TurnTool;
use App\Domain\Company\Persona\AssistantPersonas;
use App\Domain\People\Person;
use App\Domain\People\ReplyMode;
use App\Domain\Proposals\TurnKey;
use App\Domain\Rooms\Outbound\CheckedReply;
use App\Domain\Rooms\Outbound\CustomerOutbox;
use App\Domain\Rooms\RoomCustomer;
use App\Support\Tenancy\CompanyContext;

/**
 * Odpověď zákazníkovi `reply_customer(text, claims)` (návrh §2.2, #623): text píše Bára, kód ověří
 * tvrzení (scénář, profil řemeslníka), doplní jen fráze z tvrzení a kontrolní volání ({@see ClaimCheck}) hledá,
 * co v textu nemá oporu. Nástroj jen ověřuje: odpověď po kontrole vrátí ve výsledku a pošle ji režim
 * ({@see TurnMode::handOver()}) s výslovným stropem ({@see VerdictCeiling::explicit()}), nástroj strop
 * nemění. Třída rizika nástroje je proto čtení (značka `Free`, zakladatel 7. 11. 2026: „Bez ceny
 * a termínu sama (Recommended)“: sama odejde odpověď, která nic nového neslibuje); co slibují tvrzení
 * (cena), rozhodne podle jejich druhu krok brány ({@see ClaimsStep}, #625). Tvrzení bez opory odpověď
 * nepustí: podle druhu dostane model další pokus, nebo tah skončí předáním
 * ({@see ClaimKind::endsTurnWithoutSupport()}).
 *
 * TODO(#478): místnost bez člověka; dokud není, text modelu v ní neodejde a jede záloha
 * (zakladatel 7. 11. 2026: „Zeptá se, až s #478 (Recommended)“).
 */
final readonly class ReplyCustomerTool implements Free, TurnTool
{
    public const string NAME = 'reply_customer';

    /** Kolik neúspěšných volání tah má: nález a jeden další pokus, po druhém jde tah rovnou do zálohy (návrh §2.2). */
    public const int MAX_FAILED_CALLS = 2;

    private const string DESCRIPTION = 'Odpoví zákazníkovi. Zákazník dostane jen to, co pošleš tímhle nástrojem, text mimo něj k němu nedojde. '
        .'Piš vlastními slovy. Na začátek první zprávy v rozhovoru se pozdrav a představení přidají samy, takže se nezdrav ani nepředstavuj a jdi rovnou k věci. '
        .'Před odesláním proběhne kontrola: cena, termín, sleva, slib ani dostupnost bez tvrzení neodejdou. '
        .'Když kontrola něco najde, dostaneš důvod a máš jeden další pokus. '
        .'Cenu řekneš jen z potvrzeného ceníku ve scénáři, tvrzením price: místo částky napiš {claim:n} a částka se doplní sama. '
        .'Odpověď s cenou může počkat na souhlas řemeslníka. Cenu, která v ceníku není, neříkej, tu řekne řemeslník. '
        .'Termín tudy zatím neřekneš, na ten se zeptej řemeslníka. '
        .'Odesláním odpovědi tah končí, takže všechno ostatní, i otázku na řemeslníka, udělej před ní.';

    public const string SENT = 'Odpověď odešla zákazníkovi.';

    public const string ALREADY_SENT = 'Odpověď v tomto tahu už odešla, druhá neodejde.';

    public const string NO_ATTEMPTS = 'Pokusy na odpověď došly, nic neodešlo.';

    public const string CANNOT_REPLY = 'Tady odpověď neodejde.';

    public const string NOT_SENT = 'Odpověď neodešla, přepiš ji a zavolej nástroj znovu.';

    /** Zpráva řemeslníkovi u odpovědi, která odešla bez ptaní, podle rodu persony: ženský, mužský tvar. */
    private const array NOTICE = ['Zákazníkovi jsem rovnou odpověděla: „%s“', 'Zákazníkovi jsem rovnou odpověděl: „%s“'];

    private const array NOTICE_RESUMED = ['Zákazníkovi jsem rovnou odpověděla.', 'Zákazníkovi jsem rovnou odpověděl.'];

    public function __construct(private ClaimKinds $kinds, private TurnJournal $journal) {}

    public function name(): string
    {
        return self::NAME;
    }

    public function definition(): Tool
    {
        return new Tool(self::NAME, self::DESCRIPTION, json_encode(StrictSchema::object([
            'text' => ['type' => 'string', 'description' => 'Zpráva pro zákazníka.'],
            'claims' => [
                'type' => 'array',
                'description' => 'O co se odpověď opírá. Doptávání žádné tvrzení nepotřebuje, pak pošli prázdný seznam.',
                'items' => ['anyOf' => array_map(fn (ClaimKind $kind) => $kind->schema(), $this->kinds->all())],
            ],
        ]), StrictSchema::JSON_FLAGS), strict: true);
    }

    public function riskType(): string
    {
        return self::class;
    }

    public function person(ToolCall $call, AssistantTurn $turn): ?string
    {
        return null;
    }

    public function defer(ToolCall $call, ToolRun $run): ?Deferral
    {
        return null;
    }

    public function modes(): array
    {
        return [AssistantMode::Customer];
    }

    public function run(ToolCall $call, ToolRun $run): ToolOutcome
    {
        $turn = $run->turn;

        // Obnovený tah: zpráva pod klíčem volání už je, kontrola se neopakuje a nic se neposílá. Zpráva
        // řemeslníkovi u „proveď a oznam“ vznikla před odesláním a pod svým klíčem už je (`TurnNotice`).
        if ($this->holds($turn, [$run->idempotencyKey])) {
            return new ToolOutcome(self::SENT, notice: $this->notice($turn, null), endsTurn: true);
        }

        return $this->refusal($turn) ?? $this->notSent($run) ?? $this->checked($call, $run);
    }

    /**
     * Odešla už v tahu odpověď? Podle zpráv pod klíči volání tohoto nástroje, ne podle výsledku
     * volání: odmítnutá zpráva se nepočítá a zpráva z tahu, který spadl před zápisem výsledku, ano.
     */
    public function replied(AssistantTurn $turn): bool
    {
        return $this->holds($turn, $this->journal->steps($turn)->callKeys(self::NAME));
    }

    /** Proč volání nesmí ani ke kontrole (bez placeného volání modelu), nebo `null`. */
    private function refusal(AssistantTurn $turn): ?ToolOutcome
    {
        // Klíč tahu má šablona zálohy z úklidu, po které tah spadl dřív, než skončil: odpověď už nejde.
        if ($this->replied($turn) || $this->holds($turn, [TurnKey::final($turn->id)])) {
            return ToolOutcome::endingError(self::ALREADY_SENT);
        }
        if ($this->failedCalls($turn) >= self::MAX_FAILED_CALLS) {
            return ToolOutcome::endingError(self::NO_ATTEMPTS);
        }

        return $this->reachable($turn) ? null : ToolOutcome::endingError(self::CANNOT_REPLY);
    }

    /**
     * Obnovený tah: volání výsledek už má a zpráva pod jeho klíčem není, takže neodešlo. Text, který
     * kontrola nebo odchozí zprávy zamítly, se znovu neověřuje ani neposílá. Kroky důvod neukládají:
     * tah, který spadl hned po odmítnutí z odchozích zpráv, dostane stejně jako po nálezu další pokus;
     * zákazník má i tak nejvýš jednu zprávu.
     */
    private function notSent(ToolRun $run): ?ToolOutcome
    {
        return $this->journal->steps($run->turn)->hasResultUnder($run->idempotencyKey) ? ToolOutcome::error(self::NOT_SENT) : null;
    }

    /** Kolik pokusů tah spotřeboval. Registr se bere až tady: rozhodnutí brány závisí na nástrojích. */
    private function failedCalls(AssistantTurn $turn): int
    {
        return $this->journal->steps($turn)->failedCalls(self::NAME, app(GateDecisions::class));
    }

    /**
     * Neúspěšné volání: s dalším pokusem dostane model `$retry`. Bez něj tah končí a výsledek nese jen
     * `$reason`, bez výzvy, kterou by už nikdo neplnil.
     */
    private function failed(AssistantTurn $turn, string $retry, ?string $reason = null): ToolOutcome
    {
        return $this->failedCalls($turn) + 1 >= self::MAX_FAILED_CALLS
            ? ToolOutcome::endingError(trim(self::NO_ATTEMPTS.' '.$reason))
            : ToolOutcome::error($retry);
    }

    /** Smí text modelu do místnosti: má člověka a není v režimu „mluvím jen já“ (invariant §1.3). */
    private function reachable(AssistantTurn $turn): bool
    {
        return CompanyContext::run($turn->companyId, function () use ($turn): bool {
            $personId = RoomCustomer::of($turn->subjectId);

            return $personId !== null && Person::query()->findOrFail($personId)->reply_mode !== ReplyMode::Silent;
        });
    }

    /** Tvrzení, kontrakt zástupných míst a kontrolní volání; projde jen celé. */
    private function checked(ToolCall $call, ToolRun $run): ToolOutcome
    {
        $turn = $run->turn;
        $replyClaims = app(ReplyClaims::class);
        [$script, $claims] = $replyClaims->of($call, $turn);
        $phrases = [];
        $supports = [];

        foreach ($claims as $index => ['claim' => $claim, 'kind' => $kind, 'support' => $support]) {
            if ($kind === null || $support === null) {
                return $this->unsupported($turn, $index + 1, $kind);
            }
            $phrase = CompanyContext::run($turn->companyId, fn () => $kind->phrase($claim, $script));
            $phrases[] = $phrase;
            $supports[] = ['kind' => $kind->name(), ...$support, ...($phrase === null ? [] : ['phrase' => $phrase])];
        }
        if ($this->aboveGate($replyClaims, $claims, $run)) {
            return $this->failed($turn, self::NOT_SENT, 'Odpověď neodešla.');
        }
        $input = $call->input['text'] ?? null;
        $text = new ClaimText(is_string($input) ? $input : '', $phrases);
        $violation = $text->violation();

        return $violation === null ? $this->afterCheck($turn, $text->rendered(), $supports) : $this->failed($turn, $violation);
    }

    /**
     * Tvrzení slibují víc, než brána pustila? Brána rozhodla nad svým snímkem scénáře; když položka
     * mezi bránou a nástrojem (i po obnově tahu) dostala oporu, rozhodnutí tříd rizika tvrzení teď
     * přesáhne strop verdiktu z brány a odpověď neodejde. Bez stropu platí nejpřísnější (fail-closed).
     *
     * @param  list<array{claim: array<string, mixed>, kind: ClaimKind|null, support: array<string, mixed>|null}>  $claims
     */
    private function aboveGate(ReplyClaims $replyClaims, array $claims, ToolRun $run): bool
    {
        $actor = $run->actor();
        $person = CompanyContext::run($run->turn->companyId, fn () => RoomCustomer::of($run->turn->subjectId));
        $decision = $replyClaims->decision($claims, $actor, $person);

        return $decision !== null && ($actor->ceiling ?? VerdictCeiling::freeOnly())->refusal($decision) !== null;
    }

    /**
     * Tvrzení `$number` nemá oporu: druh rozhodne, jestli model dostane další pokus, nebo tah hned
     * skončí zálohou předání ({@see ClaimKind::endsTurnWithoutSupport()}).
     */
    private function unsupported(AssistantTurn $turn, int $number, ?ClaimKind $kind): ToolOutcome
    {
        if ($kind?->endsTurnWithoutSupport() === true) {
            return ToolOutcome::endingError("Tvrzení {$number} není ve scénáři, zákazník ho neuslyší. Nic neodešlo, věc převezme řemeslník.");
        }

        return $this->failed($turn, "Tvrzení {$number} nemá oporu, nic neodešlo. Oprav ho, nebo se na to zeptej řemeslníka.", "Tvrzení {$number} nemá oporu.");
    }

    /**
     * Kontrola dostane k tvrzením i otázky řemeslníkovi, které tah doopravdy položil: jazyk posoudí
     * model, kód dodá fakta (rozhodnutí manažera k #626). Není to druh tvrzení, model je neposílá.
     *
     * @param  list<array<string, mixed>>  $supports
     */
    private function afterCheck(AssistantTurn $turn, string $text, array $supports): ToolOutcome
    {
        $questions = array_map(fn (array $content) => ['kind' => ClaimCheck::TRADESMAN_QUESTION, 'content' => $content], app(TurnQuestion::class)->askedContents($turn));
        $findings = app(ClaimCheck::class)->findings($turn->companyId, $text, [...$supports, ...$questions]);

        if ($findings === []) {
            return new ToolOutcome(self::SENT, notice: $this->notice($turn, $text), reply: new CheckedReply($text), endsTurn: true);
        }
        $reason = 'Odpověď neodešla, tohle v ní nemá tvrzení: '.implode('; ', $findings).'.';

        return $this->failed($turn, "{$reason} Přepiš ji bez toho a zavolej nástroj znovu, nebo se na to zeptej řemeslníka.", $reason);
    }

    /**
     * Co řemeslník dostane, když odpověď odešla bez ptaní, protože oblast povolil (rozhodnutí brány
     * „proveď a oznam“); jinde se zpráva nepoužije. `$text` = `null` u obnovy, kde zpráva už je.
     *
     * TODO(#58): zpráva vznikne dřív, než odpověď přijmou odchozí zprávy (pořadí rozhodnutí a předání
     * režimem v `ToolCalls`); když ji odmítnou, řemeslník má zprávu o odpovědi, která neodešla.
     */
    private function notice(AssistantTurn $turn, ?string $text): string
    {
        $persona = CompanyContext::run($turn->companyId, fn () => app(AssistantPersonas::class)->of($turn->companyId));

        return $text === null ? $persona->gender->pick(...self::NOTICE_RESUMED) : sprintf($persona->gender->pick(...self::NOTICE), $text);
    }

    /**
     * @param  list<string>  $keys
     */
    private function holds(AssistantTurn $turn, array $keys): bool
    {
        return CompanyContext::run($turn->companyId, fn () => app(CustomerOutbox::class)->hasMessage($keys));
    }
}
