<?php

namespace App\Domain\Assistant\Modes\Customer;

use App\Domain\Actions\Actor;
use App\Domain\Actions\Ceiling\VerdictCeiling;
use App\Domain\Actions\Outcome;
use App\Domain\Actions\Result;
use App\Domain\Assistant\AssistantTurn;
use App\Domain\Assistant\FollowUp\LeftWaiting\CustomerLeftWaiting;
use App\Domain\Assistant\Internal\TurnJournal;
use App\Domain\Assistant\Internal\TurnStop;
use App\Domain\Assistant\Outcome\ToolTemplate;
use App\Domain\Assistant\Replies\HandoffTemplate;
use App\Domain\Assistant\Replies\Owed\OwedTemplates;
use App\Domain\Assistant\Replies\ReplyPendingTemplate;
use App\Domain\Assistant\Tools\ReplyCustomer\ReplyCustomerTool;
use App\Domain\Assistant\Tools\ReplyCustomer\WaitingReply\WaitingReplyStands;
use App\Domain\Assistant\Tools\ToolOutcome;
use App\Domain\Proposals\Proposal;
use App\Domain\Proposals\Proposals;
use App\Domain\Proposals\ProposalStatus;
use App\Domain\Proposals\TurnKey;
use App\Domain\Proposals\Types\Approval\ApprovalType;
use App\Domain\Rooms\InitiatedBy;
use App\Domain\Rooms\Outbound\CustomerOutbox;
use App\Domain\Rooms\Outbound\Links\MessageLinkRef;
use App\Domain\Rooms\Outbound\Templates\MessageTemplate;
use App\Domain\Rooms\Outbound\Templates\MessageTemplates;
use App\Domain\Rooms\Outbound\Templates\TemplateClaim;
use App\Domain\Rooms\RoomCustomer;
use App\Support\Tenancy\CompanyContext;
use Illuminate\Support\Facades\Log;
use LogicException;

/**
 * Co režim zákazník předá zákazníkovi z výsledku volání ({@see CustomerMode::handOver()}): odpověď po
 * kontrole, šablonu k odpovědi na kartě schválení (#630), nebo šablonu, kterou volání posílá místo
 * odpovědi (šablona předání u samotného předání, #1069). Text šablon je z kódu, ne z modelu, a jde mimo
 * bránu: strop verdiktu nastaví výslovně ({@see VerdictCeiling::explicit()}, #344). Každá zpráva má klíč
 * odvozený z klíče volání, po pádu tahu se nic neposílá podruhé. Šablona jde s původem, který určí její modul
 * ({@see MessageTemplate::turnOrigin()}): odejde jako odpověď, ale odpovědí není, zákazník pořád čeká (#529).
 * Šablona odejde, jen když ji zákazník potřebuje ({@see self::owed()}, #1182): na jeho zprávu ještě nic nemá a slib,
 * že se ozve řemeslník, nedostane podruhé, dokud se řemeslník neozval.
 */
final readonly class CustomerDelivery
{
    /** TODO(#746): text pro model bez evalu. Šablona z volání neodešla, oznámení řemeslníkovi taky ne. */
    public const string TEMPLATE_NOT_SENT = 'Zpráva zákazníkovi neodešla a řemeslník o ní zprávu nedostal.';

    public function __construct(
        private CustomerOutbox $outbox,
        private MessageTemplates $templates,
        private ReplyCustomerTool $reply,
        private TurnJournal $journal,
        private OwedTemplates $owed,
    ) {}

    /**
     * Odpověď po kontrole pošle zákazníkovi s klíčem volání; po pádu ji volání vrátí bez odpovědi,
     * takže se neposílá znovu. Text prošel tvrzeními a kontrolou v nástroji a jde mimo bránu se stropem
     * verdiktu nastaveným výslovně ({@see VerdictCeiling::explicit()}). Odmítnutí je chyba volání: zpráva
     * pod klíčem nevznikne, model se znovu nevolá a tah skončí zálohou, protože režim zprávu nenajde.
     * Bloky zákazník nedostává, nástroje, které je podávají, režim nemá.
     */
    public function handOver(Actor $actor, AssistantTurn $turn, string $callKey, ToolOutcome $outcome): ToolOutcome
    {
        if ($outcome->handover->template !== null) {
            return $this->templated($actor, $turn, $callKey, $outcome, $outcome->handover->template);
        }
        $card = $this->reply->awaitsApproval($turn, $callKey, $outcome) ? $outcome->proposalId : null;

        if ($card === null && $outcome->handover->reply === null) {
            return $outcome;
        }
        // Těsně před odesláním: tah, který psal nad cizími zprávami, nic nepředá (#692).
        if ($this->stopped($actor, $turn, $callKey, $outcome)) {
            return ToolOutcome::endingError(ReplyCustomerTool::CANNOT_REPLY);
        }
        if ($card !== null) {
            return $this->meanwhile($actor, $turn, $callKey, $outcome);
        }
        $reply = $outcome->handover->reply;
        $sender = $actor->under(VerdictCeiling::explicit());
        // Kanál na přání zákazníka (#1593) jen z nabídky: nedosažitelný je odmítnutí, ne tiché přepnutí.
        $result = CompanyContext::run($turn->companyId, fn (): Result => $this->outbox->send($sender, $turn->subjectId, $reply, InitiatedBy::Reply, null, $callKey, $turn->lastInput(), $reply->via, $reply->via !== null));

        if ($result->ok()) {
            $this->withdrawStale($actor, $turn, $callKey);

            return $outcome;
        }
        Log::warning('Odchozí zprávy odmítly odpověď po kontrole, zákazník dostane šablonu předání.', ['turn_id' => $turn->id, 'code' => $result->data['code'] ?? null, 'reason' => $result->reason]);

        // Zpráva řemeslníkovi „rovnou odpověděla“ po chybě nevznikne: jádro tahu ji zakládá až po předání (#1614).
        return ToolOutcome::endingError(ReplyCustomerTool::CANNOT_REPLY);
    }

    /**
     * Odpověď nebo šablona z volání (samotné předání, review #2041 S1) odešla rovnou: čekající odpověď téže místnosti, kterou
     * podle modelu ruší (`waiting_reply_stands` false, {@see WaitingReplyStands::staleAfter()}, #1990), Bára stáhne, jinak by
     * po schválení odešel zastaralý text. Platí-li dál, čeká na schválení. Stažení Bárou zákazníkovi „ozve se vám sám“
     * nepošle a model o něm nic nedostane; když se nepovede (karta mezitím vyřízená), zůstane jen záznam v logu.
     */
    private function withdrawStale(Actor $actor, AssistantTurn $turn, string $callKey): void
    {
        $stale = app(WaitingReplyStands::class)->staleAfter($turn, $callKey);
        $result = $stale === null ? null : app(Proposals::class)->withdraw($actor, $stale, "{$callKey}:stale:{$stale}");
        if ($result !== null && ! $result->ok()) {
            Log::info('Čekající odpověď, kterou nová ruší, se stáhnout nepodařila (třeba ji řemeslník mezitím vyřídil).', ['turn_id' => $turn->id, 'proposal_id' => $stale, 'code' => $result->data['code'] ?? null]);
        }
    }

    /**
     * Záloha: šablona `$template` (šablona předání, v úsporném režimu potvrzení příjmu, #1121) jako odpověď na vstup
     * `$replyTo` pod klíčem zálohy tahu ({@see TurnKey::final()}), s původem, který šablona řekne sama.
     */
    public function fallbackHandoff(Actor $actor, AssistantTurn $turn, string $replyTo, string $template): void
    {
        $result = $this->send($actor, $turn, $template, TurnKey::final($turn->id), $replyTo);

        if ($result->ok()) {
            Log::info(self::notNeeded($result) ? 'Šablonu zálohy zákazník nepotřeboval, neodešla.' : 'Zákazník dostal šablonu zálohy.', ['turn_id' => $turn->id, 'template' => $template]);
        } else {
            Log::warning('Odchozí zprávy šablonu zálohy odmítly, předání řemeslníkovi slibuje víc.', ['turn_id' => $turn->id, 'template' => $template, 'code' => $result->data['code'] ?? null, 'reason' => $result->reason]);
        }
    }

    /**
     * Šablona, kterou volání posílá místo odpovědi (#1069), pod klíčem z klíče volání ({@see TurnKey::template()}):
     * je to odpověď tahu ({@see ReplyCustomerTool::replied()}) a záloha po ní nevznikne. Tah, který přestal platit,
     * nic nepošle a skončí jako každý zastavený tah; výsledek volání se nemění, odkazy v něm (otázka, která už
     * čeká) patří do kroku i tak. Když šablonu odchozí zprávy odmítnou, tah skončí zálohou předání. Výsledek, který
     * řemeslníkovi slibuje oznámení až po odeslání ({@see ToolOutcome::$pendingNotice}, odkaz na přijetí nabídky, #1962),
     * dostane chybu, kdykoli šablona neodešla (tah zastavený, odmítnutá, nebo ji zákazník nepotřeboval): oznámení pak
     * nevznikne a model ani paměť nástrojů nečtou, že odešla.
     */
    private function templated(Actor $actor, AssistantTurn $turn, string $callKey, ToolOutcome $outcome, ToolTemplate $template): ToolOutcome
    {
        if (app(TurnStop::class)->applies($turn)) {
            return $this->unsent($outcome);
        }
        $result = $this->send($actor, $turn, $template->name, TurnKey::template($callKey), $turn->lastInput(), $template->link, ...$template->claims);

        if ($result->ok()) {
            $this->withdrawStale($actor, $turn, $callKey);
            Log::info(self::notNeeded($result) ? 'Šablonu z volání zákazník nepotřeboval, neodešla.' : 'Zákazník dostal šablonu z volání.', ['turn_id' => $turn->id, 'template' => $template->name]);
        } else {
            Log::warning('Odchozí zprávy odmítly šablonu z volání, tah skončí zálohou předání.', ['turn_id' => $turn->id, 'template' => $template->name, 'code' => $result->data['code'] ?? null, 'reason' => $result->reason]);
        }

        return $result->ok() && ! self::notNeeded($result) ? $outcome : $this->unsent($outcome);
    }

    /** Výsledek volání, jehož šablona neodešla: s oznámením po odeslání chyba bez oznámení, jinak beze změny. */
    private function unsent(ToolOutcome $outcome): ToolOutcome
    {
        return $outcome->pendingNotice === null ? $outcome : ToolOutcome::endingError(self::TEMPLATE_NOT_SENT);
    }

    /** Přestal tah platit? Pak se stáhne i karta, kterou volání založilo; zpráva „rovnou odpověděla“ po chybě předání nevznikne. */
    private function stopped(Actor $actor, AssistantTurn $turn, string $callKey, ToolOutcome $outcome): bool
    {
        if (! app(TurnStop::class)->applies($turn)) {
            return false;
        }
        if ($outcome->proposalId !== null) {
            app(Proposals::class)->withdraw($actor, $outcome->proposalId, "{$callKey}:stopped");
        }

        return true;
    }

    /**
     * Odpověď čeká na kartě schválení (#630): zákazník hned dostane šablonu bez ceny pod klíčem
     * odvozeným z klíče volání, takže je to jediná zpráva tahu a záloha předání po ní nevznikne
     * ({@see CustomerMode::answered()}); řemeslník má jen kartu. Tah končí (rozhodnutí manažera 7. 11. 2026:
     * zákazník v tahu nejvýš jednu odpověď), i když odchozí zprávy šablonu odmítnou: druhá odpověď by
     * šla mimo kartu. Pak tah skončí zálohou a karta se stáhne (rozhodnutí zakladatele 9. 11. 2026
     * k #796: „Kartu stáhnout, jen předání (Recommended)“): zákazníkovi zůstane „řekne vám to
     * řemeslník“ a řemeslník má jednu věc k vyřízení, předání. V režimu „mluvím jen já“ Bára slibovat, že se
     * ozve, nesmí: zákazník dostane šablonu předání, jedinou zprávu tahu (invariant §1.3, #1071).
     *
     * Když kartu řemeslník zamítne nebo stáhne, nebo schválená neprojde, dostane zákazník šablonu „ozve se vám
     * sám“ ({@see CustomerLeftWaiting}, #1072). Když v tahu karty kdekoli odešla šablona předání (třeba tady pod
     * {@see TurnKey::pending()} v režimu „mluvím jen já“), už ji nedostane. Rozhoduje šablona, která v tahu
     * skutečně odešla, ne aktuální režim, a ne odmítnutí v odchozích zprávách (to by řemeslníkovi hlásilo falešné
     * „nepovedlo se poslat“).
     *
     * Šablonu, kterou zákazník nepotřebuje ({@see self::owed()}), tah nepošle a kartu nechá (#1182): třeba v tahu z karty,
     * kdy zákazník nic nového nenapsal a na svou zprávu už reakci má. Tah je pak vyřízený ({@see self::spared()}). Stejně
     * šablonu, kterou zákazník dostal už ke kartě, kterou tahle nahradila ({@see self::promisedInChain()}, #1990 N1).
     */
    private function meanwhile(Actor $actor, AssistantTurn $turn, string $callKey, ToolOutcome $outcome): ToolOutcome
    {
        $template = $this->meanwhileTemplate($turn);
        $result = $this->promisedInChain($turn, [(string) $outcome->proposalId], $template) ? null : $this->send($actor, $turn, $template, TurnKey::pending($callKey), $turn->lastInput());

        if ($result !== null && ! $result->ok()) {
            Log::warning('Odchozí zprávy odmítly šablonu k odpovědi na kartě, karta se stáhne a zákazník dostane šablonu předání.', ['turn_id' => $turn->id, 'code' => $result->data['code'] ?? null, 'reason' => $result->reason]);
            if ($outcome->proposalId !== null) {
                app(Proposals::class)->withdraw($actor, $outcome->proposalId, "{$callKey}:refused");
            }
        }

        return new ToolOutcome($outcome->text, false, $outcome->actionInvocationId, $outcome->proposalId, endsTurn: true);
    }

    /**
     * Šablona `$template` jako odpověď tahu na vstup `$replyTo` pod klíčem `$key`, s původem z modulu šablony. Když pod klíčem zpráva už je
     * (tah spadl po zařazení), vrátí se bez porovnání textu: text šablony skládá persona a zastupovaný člen
     * (#1061) a mezi pádem a novým pokusem se smí změnit, třeba když model doplní tvary jména. Jde mimo bránu se stropem
     * verdiktu nastaveným výslovně. Stejnou cestou jde i šablona předání k odpovědi, kterou zastavil režim „mluvím jen já“ (#1175).
     * Šablonu, kterou zákazník nepotřebuje ({@see self::owed()}), nepošle a vrátí úspěch bez zprávy s příznakem `spared`
     * ({@see self::notNeeded()}): není co odmítnout, ale odeslaná není (#1182). Šablona s odkazem ho dostane v `$link`
     * (odkaz na přijetí nabídky, #1962), šablona s tvrzeními je dostane v `$claims`.
     */
    public function send(Actor $actor, AssistantTurn $turn, string $template, string $key, string $replyTo, ?MessageLinkRef $link = null, TemplateClaim ...$claims): Result
    {
        if (CompanyContext::run($turn->companyId, fn (): bool => $this->outbox->hasMessage([$key]))) {
            return new Result(Outcome::Ok, null, replayed: true);
        }
        if (! CompanyContext::run($turn->companyId, fn (): bool => $this->owed($turn, $template, $replyTo))) {
            Log::info('Šablonu zákazník nepotřebuje, neodejde.', ['turn_id' => $turn->id, 'template' => $template]);

            return new Result(Outcome::Ok, null, ['spared' => true]);
        }

        $rendered = $this->templates->renderWith($template, $link, ...$claims);
        $origin = $rendered->turnOrigin() ?? throw new LogicException("Šablonu {$template} tah zákazníkovi neposílá: nemá původ odpovědi tahu.");

        return $this->outbox->send($actor->under(VerdictCeiling::explicit()), $turn->subjectId, $rendered, $origin, null, $key, $replyTo);
    }

    /**
     * Zastaví zákaz kontaktu šablonu `$template` jako odpověď tahu `$turn` (#1038)? Rozhoduje původ, se kterým ji tah posílá
     * ({@see MessageTemplate::turnOrigin()}); pravidlo drží {@see OwedTemplates::refused()}, totéž pro {@see self::owed()}
     * i pro předání, které podle toho řekne řemeslníkovi, jestli zákazník reakci dostal (`customer_notified`).
     */
    public function refusedTemplate(AssistantTurn $turn, string $template): bool
    {
        return CompanyContext::run($turn->companyId, fn (): bool => $this->owed->refused($turn->subjectId, $this->templates->get($template)->turnOrigin()));
    }

    /**
     * Čeká odpověď tahu na kartě schválení a šablonu k ní zákazník nedostal, protože ji nepotřeboval ({@see self::owed()})?
     * Tah je pak vyřízený jako po šabloně: věc má řemeslník na kartě, záloha ani předání nevzniknou (#1182). Karta stažená
     * po odmítnutí šablony nebo po zastavení tahu se nepočítá, tah skončí zálohou jako dřív.
     */
    public function spared(AssistantTurn $turn): bool
    {
        $keys = $this->journal->steps($turn)->callKeys(ReplyCustomerTool::NAME);
        if ($keys === []) {
            return false;
        }
        $template = $this->meanwhileTemplate($turn);

        $cards = CompanyContext::run($turn->companyId, fn (): array => Proposal::query()->whereIn('idempotency_key', $keys)
            ->where('type', ApprovalType::NAME)->where('status', '!=', ProposalStatus::Withdrawn)->pluck('id')->all());

        return $cards !== [] && ($this->promisedInChain($turn, $cards, $template) || ! CompanyContext::run($turn->companyId, fn (): bool => $this->owed($turn, $template, $turn->lastInput())));
    }

    /**
     * Slíbila šablonu `$template` už některá karta, kterou karty `$cardIds` nahradily ({@see CustomerLeftWaiting::sentInChain()},
     * #1990 N1)? Nástupce je táž věc: „ověřím a ozvu se“ i šablonu předání dostane zákazník za řetěz nejvýš jednou.
     *
     * @param  array<mixed>  $cardIds
     */
    private function promisedInChain(AssistantTurn $turn, array $cardIds, string $template): bool
    {
        return CompanyContext::run($turn->companyId, fn (): bool => Proposal::query()->whereKey($cardIds)->whereNotNull('supersedes_id')->get()
            ->contains(fn (Proposal $card): bool => ($prior = $card->predecessor()) !== null && CustomerLeftWaiting::sentInChain($prior, $template)));
    }

    /** Je výsledek {@see self::send()} šablona, kterou zákazník nepotřeboval, takže neodešla? */
    public static function notNeeded(Result $result): bool
    {
        return $result->ok() && ($result->data['spared'] ?? false) === true;
    }

    /**
     * Potřebuje zákazník šablonu `$template` jako reakci tahu `$turn` na svou zprávu `$replyTo` (#1182)? Pravidlo drží
     * {@see OwedTemplates}, stejné jako u šablony z myšlení. Zákazník se zákazem kontaktu šablonu nedostane (#1038,
     * výjimka z §1.3): nedluží se mu, takže v `meanwhile()` karta zůstane a tah je vyřízený.
     */
    private function owed(AssistantTurn $turn, string $template, string $replyTo): bool
    {
        return $this->owed->owed($turn->subjectId, $template, $this->templates->get($template)->turnOrigin(), $replyTo, $turn->id);
    }

    /** Šablona k odpovědi na kartě: „ověřím a ozvu se“, v režimu „mluvím jen já“ šablona předání (#1071). */
    private function meanwhileTemplate(AssistantTurn $turn): string
    {
        return CompanyContext::run($turn->companyId, fn (): bool => RoomCustomer::silent($turn->subjectId)) ? HandoffTemplate::NAME : ReplyPendingTemplate::NAME;
    }
}
