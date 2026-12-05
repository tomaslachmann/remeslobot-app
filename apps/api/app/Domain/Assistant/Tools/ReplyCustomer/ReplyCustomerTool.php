<?php

namespace App\Domain\Assistant\Tools\ReplyCustomer;

use App\Domain\Actions\Ceiling\VerdictCeiling;
use App\Domain\Actions\Risk\Free\Free;
use App\Domain\Ai\Schemas\StrictSchema;
use App\Domain\Ai\Tool;
use App\Domain\Ai\ToolCall;
use App\Domain\Assistant\AssistantMode;
use App\Domain\Assistant\AssistantTurn;
use App\Domain\Assistant\ClaimChecks\ClaimCheck;
use App\Domain\Assistant\Gate\Claims\ClaimsStep;
use App\Domain\Assistant\Gate\SilentCustomer\SilentCustomerStep;
use App\Domain\Assistant\Internal\TurnJournal;
use App\Domain\Assistant\Modes\TurnMode;
use App\Domain\Assistant\Outgoing\CustomerReply\CustomerReplyChannel;
use App\Domain\Assistant\Outgoing\OutgoingText;
use App\Domain\Assistant\Subjects\TurnSubjects;
use App\Domain\Assistant\Tools\AnswerSchemaTool;
use App\Domain\Assistant\Tools\Deferral;
use App\Domain\Assistant\Tools\ReplyCustomer\Claims\ClaimKinds;
use App\Domain\Assistant\Tools\ReplyCustomer\Draft\ReplyDraft;
use App\Domain\Assistant\Tools\ReplyCustomer\Handoff\ReplyHandoff;
use App\Domain\Assistant\Tools\ToolOutcome;
use App\Domain\Assistant\Tools\ToolRun;
use App\Domain\Company\Persona\AssistantPersona;
use App\Domain\Company\Persona\AssistantPersonas;
use App\Domain\Proposals\Commands\CustomerReply\CustomerReplyCommand;
use App\Domain\Proposals\Proposal;
use App\Domain\Proposals\TurnKey;
use App\Domain\Proposals\Types\Approval\ApprovalType;
use App\Domain\Rooms\InitiatedBy;
use App\Domain\Rooms\Outbound\CheckedReply;
use App\Domain\Rooms\Outbound\CustomerOutbox;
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
 * ({@see ClaimKind::endsTurnWithoutSupport()}). Když brána rozhodne „navrhni“ (cena bez povolení, nebo každá
 * odpověď v režimu „mluvím jen já“, {@see SilentCustomerStep}, #1071), odpověď jde na kartu
 * schválení ({@see defer()}, #630); zákazník mezitím dostane šablonu a tah končí (režim,
 * {@see TurnMode::handOver()}). Když Bára věc nechává na řemeslníkovi (tvrzení `handoff`, #629), položí
 * mu otázku ({@see ReplyHandoff::handedOff()}): samotné předání končí tah a šablonu předání zákazníkovi
 * pošle režim z výsledku volání (#1069), vedle jiných tvrzení odpověď pokračuje a otázka vznikne vedle ní.
 *
 * V místnosti bez člověka odpověď odejde, jen když má kudy odepsat: Bára se zeptá, s kým mluví (#478,
 * zakladatel: „Zeptá se, pak navrhne“); jinak jede záloha ({@see ReplyDraft}).
 */
final readonly class ReplyCustomerTool implements AnswerSchemaTool, Free
{
    public const string NAME = 'reply_customer';

    /** Kolik nálezů tah unese: nález a jeden další pokus, po druhém nálezu jde tah rovnou do zálohy (návrh §2.2). */
    public const int MAX_FINDINGS = 2;

    /**
     * Strop formálních neúspěchů (zástupná místa, tvrzení bez opory, které tah nekončí, rada k tvrzení, dvě předání), zvlášť
     * od nálezů (#1716): kontrolu nevolají a nic z nich neodejde, tah se jimi ale nezacyklí ({@see CustomerReplyChannel}). Tah má
     * nejvýš MAX_FINDINGS + MAX_FAILED_CALLS − 1 = 4 neúspěšná volání odpovědi a nejvýš 2 kontrolní volání.
     */
    public const int MAX_FAILED_CALLS = 3;

    private const string DESCRIPTION = 'Odpoví zákazníkovi. Zákazník dostane jen to, co pošleš tímhle nástrojem, text mimo něj k němu nedojde. '
        .'Piš vlastními slovy. '
        .'Před odesláním proběhne kontrola: cena, termín, sleva, slib ani dostupnost bez tvrzení neodejdou. '
        .'Když kontrola něco najde, dostaneš důvod a máš jeden další pokus. '
        .'Cenu řekneš jen z potvrzeného ceníku ve scénáři, tvrzením price: místo ceny napiš {claim:n}. Sazba se doplní i s „od“, třeba „Pokládka je {claim:1}.“; odhad z množství se doplní jen jako rozpětí a že je to odhad, řekneš sám, třeba „Vyjde to orientačně {claim:1}.“ '
        .'Odpověď s cenou může počkat na souhlas řemeslníka. Cenu, která v ceníku není, neříkej, tu řekne řemeslník. '
        .'Čas říkáš stejně: volný čas na zaměření ze scénáře tvrzením slot, další volný čas nebo okno z list_free_slots tvrzením free_window, termín tohoto zákazníka tvrzením appointment, den ze scénáře (třeba kdy je řemeslník zpátky) tvrzením dated_topic. '
        .'Místo času napiš {claim:n}, doplní se sám i se dnem, datem a předložkou („v pátek 11. prosince v 9:00“), takže před místo předložku ani den nepiš, třeba „Zaměření je domluvené {claim:1}.“ Odpověď s časem může počkat na souhlas řemeslníka. '
        .'Co doplní {claim:n}, text kolem už neopakuje: u místa nepiš částku, „od“, „bez DPH“, den, datum, hodinu ani u předání věc a jméno řemeslníka, jinak je zákazník dostane dvakrát. '
        .'Termín, který čeká na potvrzení řemeslníka, neříkej, řekni zákazníkovi, že to ověříš. Když volno není nebo tomu brání dohoda, zeptej se řemeslníka přes ask_tradesman. '
        .'Když o něčem musí rozhodnout řemeslník (sleva, reklamace, termín práce, který nejde domluvit přes volné časy), nic neslibuj a přidej tvrzení handoff: řekneš mu to ty. Když je to jediné tvrzení, tvůj text se neposílá a zákazník dostane krátkou větu, že mu to řekne řemeslník sám. Když zákazníkovi říkáš i něco jiného (třeba cenu), dej do textu {claim:n} za tvrzení handoff: doplní se tam celá část věty, že se zeptáš, i s věcí a jménem řemeslníka, třeba „Vyjde to orientačně {claim:1}, {claim:2}.“ Novou otázku přes ask_tradesman k tomu nepokládej. Co už u řemeslníka čeká (pending_questions), znovu nepředávej: pošli ask_tradesman jen s waiting_for; když zákazník přinesl něco nového a otázka má replaceable, nahraď ji přes ask_tradesman (replaces) a tvrzení handoff k tomu nepřidávej. '
        .'Odesláním odpovědi tah končí, takže všechno ostatní, i otázku na řemeslníka, udělej před ní.';

    public const string SENT = 'Odpověď odešla zákazníkovi.';

    public const string ALREADY_SENT = 'Odpověď v tomto tahu už odešla, druhá neodejde.';

    public const string NO_ATTEMPTS = 'Pokusy na odpověď došly, nic neodešlo.';

    public const string CANNOT_REPLY = 'Tady odpověď neodejde.';

    /** Jak šev odchozího textu říká odpovědi, která neprošla ({@see CustomerReplyChannel::unsent()}). */
    public const string UNSENT = 'Odpověď neodešla';

    public const string NOT_SENT = self::UNSENT.OutgoingText::REWRITE;

    public const string HANDED_OFF = 'Řemeslník to má u sebe, zákazníkovi přijde, že mu to řekne sám.';

    public const string ONE_HANDOFF = 'Řemeslníkovi předej v jedné odpovědi jen jednu věc, nic neodešlo. Pošli jedno tvrzení handoff: vyber, o čem má rozhodnout, a slevu, kterou zákazník chce, dej do requested_discount_bp.';

    /** Zpráva řemeslníkovi u odpovědi, která odešla bez ptaní, podle rodu persony: ženský, mužský tvar. */
    private const array NOTICE = ['Zákazníkovi jsem rovnou odpověděla: „%s“', 'Zákazníkovi jsem rovnou odpověděl: „%s“'];

    private const array NOTICE_RESUMED = ['Zákazníkovi jsem rovnou odpověděla.', 'Zákazníkovi jsem rovnou odpověděl.'];

    /** Věta karty s odpovědí, která čeká na souhlas: ženský, mužský tvar. */
    private const array CARD = ['Zákazníkovi bych odpověděla takhle. Můžu to poslat?', 'Zákazníkovi bych odpověděl takhle. Můžu to poslat?'];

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
                'items' => ['anyOf' => $this->kinds->customerSchemas()],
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

    /**
     * Karta schválení místo odeslání (brána rozhodla „navrhni“, #630): odpověď se složí a zkontroluje
     * stejně jako při odeslání ({@see ReplyDraft}) a řemeslník schvaluje přesně text, který zákazník
     * dostane. Po souhlasu ho doručí odložený příkaz `customer_reply`, který tvrzení ověří znovu proti
     * aktuálnímu scénáři. Když odpověď neprojde, model dostane důvod jako při odeslání. Samotné předání
     * kartu nezakládá ani tady (v režimu „mluvím jen já“ jde na kartu každá odpověď, #1071): text modelu
     * nikam nejde a vyřídí se jako při odeslání ({@see ReplyHandoff::handedOff()}).
     */
    public function defer(ToolCall $call, ToolRun $run): Deferral|ToolOutcome
    {
        $handedOff = app(ReplyHandoff::class)->handedOff($call, $run);
        if ($handedOff !== null) {
            return $handedOff;
        }
        $draft = $this->draft($call, $run, sends: false);

        return is_array($draft) ? $this->card($run->turn, $draft) : $draft;
    }

    /**
     * Tatáž karta pro odpověď z volání `$call`, která prošla a zařadila se, ale převzetí ji zastavilo, protože řemeslník
     * mezitím zapnul „mluvím jen já“ (#1175). Nese text `$text`, který zákazník měl dostat, a tvrzení volání: schválení je
     * ověří znovu (#630).
     */
    public function cardFor(AssistantTurn $turn, ToolCall $call, string $text): Deferral
    {
        $draft = $call->input['text'] ?? null;

        $claims = ReplyClaims::internalClaims($call, $this->kinds);

        return $this->card($turn, ['text' => $text, 'draft' => is_string($draft) ? $draft : '', 'claims' => $claims]);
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
        $handedOff = app(ReplyHandoff::class)->handedOff($call, $run);
        if ($handedOff !== null) {
            return $handedOff;
        }
        $draft = $this->draft($call, $run, sends: true);

        return is_array($draft)
            ? new ToolOutcome(self::SENT, notice: $this->notice($turn, $draft['text']), reply: new CheckedReply($draft['text'], $draft['claims']), endsTurn: true)
            : $draft;
    }

    /**
     * Odešla už v tahu odpověď? Podle zpráv pod klíči volání tohoto nástroje, ne podle výsledku
     * volání: odmítnutá zpráva se nepočítá a zpráva z tahu, který spadl před zápisem výsledku, ano.
     * Počítá se i šablona, kterou zákazník dostal k odpovědi na kartě ({@see awaitsApproval()},
     * {@see TurnKey::pending()}), a šablona, kterou poslal režim z výsledku kteréhokoli volání tahu
     * ({@see ToolOutcome::$template}, {@see TurnKey::template()}; dnes jen samotné předání, #1069).
     */
    public function replied(AssistantTurn $turn): bool
    {
        $steps = $this->journal->steps($turn);
        $keys = $steps->callKeys(self::NAME);

        return $this->holds($turn, [...$keys, ...array_map(TurnKey::pending(...), $keys), ...array_map(TurnKey::template(...), $steps->callKeys(null))]);
    }

    /**
     * Čeká odpověď z volání `$callKey` na kartě schválení (#630)? Podle návrhu, který výsledek nese:
     * schválení z volání tohoto nástroje, ne zpráva řemeslníkovi u odpovědi, která už odešla.
     */
    public function awaitsApproval(AssistantTurn $turn, string $callKey, ToolOutcome $outcome): bool
    {
        if ($outcome->isError || $outcome->reply !== null || $outcome->proposalId === null || ! in_array($callKey, $this->journal->steps($turn)->callKeys(self::NAME), true)) {
            return false;
        }

        return CompanyContext::run($turn->companyId, fn () => Proposal::query()->whereKey($outcome->proposalId)->where('type', ApprovalType::NAME)->exists());
    }

    /**
     * Odpověď po kontrole ({@see ReplyDraft}), nebo proč neprošla. Druhá odpověď v tahu nejde ani ke
     * kontrole: klíč tahu má šablona zálohy z úklidu, po které tah spadl dřív, než skončil.
     *
     * @return array{text: string, draft: string, claims: list<array<string, mixed>>}|ToolOutcome
     */
    private function draft(ToolCall $call, ToolRun $run, bool $sends): array|ToolOutcome
    {
        if ($this->replied($run->turn) || $this->holds($run->turn, [TurnKey::final($run->turn->id)])) {
            return ToolOutcome::endingError(self::ALREADY_SENT);
        }

        return app(ReplyDraft::class)->compose($call, $run, $sends);
    }

    /**
     * Karta s odpovědí: věta pro řemeslníka v rodě persony, odpověď (text, který řemeslník vidí a
     * zákazník dostane, text modelu se zástupnými místy a tvrzení) a vstup, na který odpovídá.
     * Původ `reply` je z režimu tahu, ne z modelu.
     *
     * @param  array{text: string, draft: string, claims: list<array<string, mixed>>}  $draft
     */
    private function card(AssistantTurn $turn, array $draft): Deferral
    {
        return new Deferral(
            app(TurnSubjects::class)->proposalSubjectOf($turn),
            $this->persona($turn)->gender->pick(...self::CARD),
            CustomerReplyCommand::call(InitiatedBy::Reply, $draft, $turn->lastInputId),
        );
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
        $gender = $this->persona($turn)->gender;

        return $text === null ? $gender->pick(...self::NOTICE_RESUMED) : sprintf($gender->pick(...self::NOTICE), $text);
    }

    private function persona(AssistantTurn $turn): AssistantPersona
    {
        return CompanyContext::run($turn->companyId, fn () => app(AssistantPersonas::class)->of($turn->companyId));
    }

    /**
     * @param  list<string>  $keys
     */
    private function holds(AssistantTurn $turn, array $keys): bool
    {
        return app(CustomerOutbox::class)->hasMessageIn($turn->companyId, $keys);
    }
}
