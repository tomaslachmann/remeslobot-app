<?php

namespace App\Domain\Assistant\Tools\SendCustomerTemplate\Guards;

use App\Domain\Assistant\AssistantTurn;
use App\Domain\Assistant\Internal\TurnJournal;
use App\Domain\Assistant\Tools\AgreementReasons\AgreementReasons;
use App\Domain\Assistant\Tools\HardCap\HardCapReached;
use App\Domain\Assistant\Tools\InitiatesCustomerMessage;
use App\Domain\Assistant\Tools\SendCustomerTemplate\SendCustomerTemplateTool;
use App\Domain\Assistant\Tools\ToolOutcome;
use App\Domain\Assistant\Tools\TurnTool;
use App\Domain\Assistant\Tools\TurnTools;
use App\Domain\Company\Company;
use App\Domain\Proposals\Commands\CustomerReply\CustomerReplyCommand;
use App\Domain\Proposals\Proposal;
use App\Domain\Proposals\Subjects\Room\RoomSubject;
use App\Domain\Rooms\InitiatedBy;
use App\Domain\Rooms\MessageDirection;
use App\Domain\Rooms\Outbound\CustomerStop;
use App\Domain\Rooms\Outbound\Origins\MessageOrigins;
use App\Domain\Rooms\Outbound\OutboundStatus;
use App\Domain\Rooms\Outbound\Rechecks\Rechecks;
use App\Domain\Rooms\Outbound\Stops\InitiatedActs;
use App\Domain\Rooms\RoomMessage;
use App\Domain\Rooms\RoomRedirect;
use App\Domain\Rooms\RoomTimeline;
use App\Domain\Rules\Authorization\Decision;
use App\Support\Tenancy\CompanyContext;
use Illuminate\Database\Eloquent\Builder;

/**
 * Pojistky zprávy ze šablony z myšlení před odesláním (#227, vyčleněné z nástroje v review #1286 L6): nic v režimu
 * „mluvím jen já“ (tah smí jen otázku a oznámení řemeslníkovi), nic nad tvrdým stropem útraty (zakladatel u #196)
 * a stejná šablona témuž zákazníkovi nejvýš jednou za den, ani když na ni zatím jen čeká karta řemeslníkovi (review #1314
 * L1: dva tahy nezaloží dvě stejné karty, ani nepošlou zprávu vedle čekající karty).
 *
 * První dvě pojistky ({@see initiating()}) a nejvýš jedna zpráva nebo karta na tah ({@see already()}) platí pro každý
 * nástroj, kterým myšlení zákazníkovi zahajuje zprávu ({@see InitiatesCustomerMessage}), i pro vlastní text po kontrole
 * (#1281), a počítají se přes všechny dohromady: šablona a vlastní text v jednom tahu nejdou.
 * TODO(#1281): tyhle obecné pojistky a texty `ALREADY_SENT`/`ALREADY_CARD` patří do neutrální složky vedle
 * {@see InitiatesCustomerMessage}, ne pod šablonu; stejně tak ohnisko a místnost zprávy (`TemplateDraft::focus()`,
 * `SendCustomerTemplateTool::room()`), které dnes čte nástroj vlastního textu i předání zvlášť (review #1348 L3).
 *
 * „Jednou za den“ se čte bez zámku: dva souběžné tahy různých subjektů téhož zákazníka (místnost a zakázka) by v
 * krátkém okně mohly zařadit dvě stejné šablony; strop 3 zahájených zpráv denně platí i tak. Vlastní text „jednou za
 * den“ nemá vůbec: dva tahy nad týmž zákazníkem (i po sobě) můžou poslat podobné doptání a drží je jen strop 3
 * zahájených zpráv denně a to, že složka ukazuje, co už odešlo (review #1348 L4; otázka v #1281). Strop a hodiny se berou
 * a nástroje z kontejneru až při volání: nástroj drží registr, který žije celý běh workeru (`TurnToolsGraphTest`). Stejně registr
 * přeověření (review #1349 L3): přeověření `offered_slots_taken` drží kalendář se scoped svátky.
 */
final readonly class TemplateGuards
{
    public const string SILENT = 'S tímhle zákazníkem mluví jen řemeslník (režim „mluvím jen já“), z přemýšlení mu nic nepíšeš. Řemeslníkovi se ozvi otázkou nebo oznámením.';

    public const string REFUSED = 'Tenhle zákazník si nepřeje, aby se mu firma sama ozývala (zákaz kontaktu): z přemýšlení mu nic nepíšeš. Řemeslníkovi se ozvi otázkou nebo oznámením, nebo mlč.';

    /** TODO(#746): nový text pro model bez evalu. */
    public const string AGREEMENT = 'S řemeslníkem máš dohodu „%s“, takže tomuhle zákazníkovi tuhle zprávu sama nezahajuješ (agreement_forbids): nic neodešlo. Řemeslníkovi se ozvi oznámením, nebo mlč.';

    /**
     * Zákaz platí jen u jedné ze zakázek zákazníka a zpráva zakázku nenese (ADR 0051, scénář 14): `%1$s` je věta dohody,
     * `%2$s` pro koho platí (zakázka). TODO(#746): nový text pro model bez evalu.
     */
    public const string WHICH_JOB = 'U jedné ze zakázek tohohle zákazníka máš s řemeslníkem dohodu „%1$s“ (platí pro: %2$s), podle které o ní sama nepíšeš, a tahle zpráva neříká, které zakázky se týká (agreement_forbids): nic neodešlo. Řemeslníka se zeptej, které zakázky se zpráva týká, nebo mu to oznam, nebo mlč.';

    public const string OVER_CAP = 'Útrata firmy dnes přešla tvrdý strop: zákazníkovi z přemýšlení nic nepíšeš. Řemeslníkovi se ozvi otázkou nebo oznámením, nebo mlč.';

    public const string SAME_TODAY = 'Šablonu %s dostal tenhle zákazník dnes už jednou, druhá neodejde.';

    /** Zařazená zpráva ještě neodešla: Bára ji nesmí vydávat za poslanou (#1522). TODO(#746): nový text pro model bez evalu. */
    public const string QUEUED = 'Zpráva se šablonou %s tomuhle zákazníkovi už je zařazená a čeká na odeslání: zatím neodešla. Druhá nevznikne.';

    public const string CARD_WAITS = 'Na zprávu se šablonou %s tomuhle zákazníkovi už u řemeslníka čeká karta; druhá nevznikne a zpráva bez ní neodejde.';

    /**
     * Proč zpráva se šablonou `$template` do místnosti `$room` z myšlení neodejde, nebo `null`; `$jobId` je zakázka,
     * o které mluví ({@see self::initiating()}). Čte ve firmě tahu.
     * Zpráva, která ve frontě ještě čeká, se počítá bez ohledu na den: `local_date` nese den zařazení a na den odeslání ho
     * přepíše až převzetí, takže připomínka zařazená večer by ráno před oknem pustila druhou a odešly by obě (review #2238 S1).
     * Stejná šablona téhož dne se počítá v jakémkoli stavu: zprávu, kterou řemeslník vrátil nebo strop stáhl, tah
     * ten den znovu neposílá. Jen zpráva, kterou přeověření stáhlo, protože její obsah přestal platit, nebo kterou fronta
     * stáhla neodeslanou po její platnosti, se nepočítá ({@see Rechecks::withoutStale()}): omluvu s časem, který mezitím
     * obsadili, nahradí omluva s jinými časy hned (review #1349 S2) a připomínku, která do lhůty neodešla, po „Ještě
     * počkat“ připomínka s novou lhůtou (#231).
     */
    public function refusal(AssistantTurn $turn, string $room, string $template, ?string $jobId): ?string
    {
        $refusal = $this->initiating($turn, $room, CustomerStop::topicOf($template), $jobId, app(InitiatedActs::class)->areaOf($template));
        if ($refusal !== null) {
            return $refusal;
        }
        if (RoomSubject::openIn($room)->where('payload->command->type', CustomerReplyCommand::NAME)->where('payload->command->input->reply->template', $template)->exists()) {
            return sprintf(self::CARD_WAITS, $template);
        }
        $today = (string) Company::current()->timezone->localDate(app(RoomTimeline::class)->clock());
        $same = app(Rechecks::class)->withoutStale(RoomMessage::query()->whereIn('room_id', RoomRedirect::merged($room))->where('direction', MessageDirection::Outbound)
            ->where('template', $template)
            // Bez karty (`assistant`), nebo schválená na kartě ({@see RoomMessage::approvedTemplate()}).
            ->where(fn (Builder $query) => $query->where('initiated_by', InitiatedBy::Assistant)->orWhereNotNull('proposal_id'))
            ->where(fn (Builder $query) => $query->where('local_date', $today)->orWhere('status', OutboundStatus::Queued)));
        // Co čeká ve frontě, zákazník ještě nedostal: výsledek to říká zvlášť, ať Bára netvrdí, že zpráva odešla.
        if ((clone $same)->where('status', OutboundStatus::Queued)->exists()) {
            return sprintf(self::QUEUED, $template);
        }

        return $same->exists() ? sprintf(self::SAME_TODAY, $template) : null;
    }

    /**
     * Proč myšlení do místnosti `$room` teď zprávu nezahájí, ať je to šablona, nebo vlastní text: zákaz kontaktu, dohoda
     * „nikdy nezahajuj“ pro téma zprávy `$topic` (#260; `null` nebo oblast mimo seznam = neznámé, drží ho každý zákaz), režim „mluvím jen já“ a tvrdý strop útraty;
     * jinak `null`. Čte ve firmě tahu. Zákaz, dohoda i režim jsou pravidla odchozích zpráv ({@see CustomerStop}), která by
     * zprávu stejně zastavila; tady běží předem, ať se za zprávu, která odejít nemůže, neplatí kontrola tvrzení a nevznikne
     * karta (review #1348 S1). Otázce ani oznámení řemeslníkovi nebrání. Tiché hodiny a strop 3 zahájených zpráv denně tu
     * nejsou: zprávu neodmítají, jen ji podrží nebo stáhnou s otázkou řemeslníkovi, a rozhodují až při převzetí.
     * `$area` je oblast šablony: zákaz přebije jen přesnější dohoda o samostatnosti v ní ({@see InitiatedActs}).
     * `$jobId` je zakázka, o které zpráva mluví (ze záznamu, jinak z ohniska tahu), nebo `null`: drží ji i dohoda na
     * jejím rozsahu (#260 b2). Zpráva tu zakázku nese dál (#137), takže zařazení i převzetí rozhodnou podle téhož cíle.
     */
    public function initiating(AssistantTurn $turn, string $room, ?string $topic, ?string $jobId, ?string $area = null): ?string
    {
        $origin = app(MessageOrigins::class)->of(InitiatedBy::Assistant);

        return $this->stopped($turn, $room, fn (): ?string => ($agreement = CustomerStop::agreement($origin, app(InitiatedActs::class)->composed($room, $topic, $jobId, area: $area))) === null ? null : sprintf(self::AGREEMENT, $agreement->sentence));
    }

    /**
     * Totéž pro vlastní text, o kterém dohody rozhodly jednou nad celým úkonem (`$decision`, `OwnTextAgreement::decision()`;
     * ADR 0051): zákaz se čte z něj. Věta jmenuje i ostatní dohody, které se u zprávy potkaly (scénář 12), a u zákazu,
     * který platí jen na některé ze zakázek zákazníka, řekne, že se neví, které se zpráva týká (scénář 14).
     */
    public function initiatingOwnText(AssistantTurn $turn, string $room, Decision $decision): ?string
    {
        return $this->stopped($turn, $room, function () use ($decision): ?string {
            $forbids = $decision->denial();
            if ($forbids === null) {
                return null;
            }
            $reasons = app(AgreementReasons::class);

            return ($decision->asksScope() ? sprintf(self::WHICH_JOB, $forbids->rule->sentence, $reasons->scope($forbids)) : sprintf(self::AGREEMENT, $forbids->rule->sentence))
                .$reasons->met($decision, $forbids);
        });
    }

    /**
     * Pořadí pojistek zahajované zprávy: zákaz kontaktu, zákaz z dohod (`$agreement` vrátí větu, nebo `null`), „mluvím
     * jen já“, tvrdý strop.
     *
     * @param  \Closure(): ?string  $agreement
     */
    private function stopped(AssistantTurn $turn, string $room, \Closure $agreement): ?string
    {
        if (CustomerStop::refusal($room, app(MessageOrigins::class)->of(InitiatedBy::Assistant)) !== null) {
            return self::REFUSED;
        }
        $forbidden = $agreement();
        if ($forbidden !== null) {
            return $forbidden;
        }
        if (CustomerStop::silent($room, allowedWhenSilent: false) !== null) {
            return self::SILENT;
        }

        return HardCapReached::for($turn) ? self::OVER_CAP : null;
    }

    /**
     * Chyba dalšího volání v tahu: tah už zákazníkovi zprávu předal, nebo na ni založil kartu (nejvýš jedno na tah,
     * přes všechny nástroje {@see InitiatesCustomerMessage}); `null`, když ještě ne. Model se dozví, co z toho, ať kartu
     * nevydává za odeslanou zprávu.
     */
    public function already(AssistantTurn $turn): ?ToolOutcome
    {
        if (! $this->handed($turn)) {
            return null;
        }

        return ToolOutcome::endingError($this->carded($turn) ? SendCustomerTemplateTool::ALREADY_CARD : SendCustomerTemplateTool::ALREADY_SENT);
    }

    /**
     * Předal už tah zákazníkovi zprávu z myšlení? Podle kroků s výsledkem bez chyby: ten zapíše jádro až po předání
     * režimem, takže zprávu, kterou odchozí zprávy odmítly, nepočítá. Tah, který spadl po zařazení zprávy, volání po
     * obnově provede znovu a výsledek pod klíčem zprávy doplní. Zprávu tah předal, když ji odchozí zprávy přijaly;
     * jestli opravdu odejde, rozhodnou až ony (strop, okno). Karta „navrhni“ zprávou není: zákazníkovi nic neodešlo,
     * čeká na řemeslníka (review #1314 L2).
     */
    public function sent(AssistantTurn $turn): bool
    {
        return $this->handed($turn) && ! $this->carded($turn);
    }

    /** Skončilo v tahu bez chyby volání některého nástroje, kterým myšlení zákazníkovi zahajuje zprávu? */
    private function handed(AssistantTurn $turn): bool
    {
        $steps = app(TurnJournal::class)->steps($turn);

        return array_any(app(TurnTools::class)->all(), fn (TurnTool $tool): bool => $tool instanceof InitiatesCustomerMessage && $steps->succeeded($tool->name()));
    }

    /** Založil tah kartu se zprávou zákazníkovi? Jinou kartu `customer_reply` myšlení nezakládá. */
    private function carded(AssistantTurn $turn): bool
    {
        return CompanyContext::run($turn->companyId, fn (): bool => Proposal::query()->where('turn_id', $turn->id)->where('payload->command->type', CustomerReplyCommand::NAME)->exists());
    }
}
