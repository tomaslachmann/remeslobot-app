<?php

namespace App\Domain\Assistant\Tools\SendCustomerTemplate;

use App\Domain\Ai\ToolCall;
use App\Domain\Assistant\Context\Dossier\Subjects\DossierSubject;
use App\Domain\Assistant\Context\Dossier\Subjects\DossierSubjects;
use App\Domain\Assistant\Decisions\Propose\ProposeDecision;
use App\Domain\Assistant\Internal\TurnRecord;
use App\Domain\Assistant\Tools\CardInResult\CardInResult;
use App\Domain\Assistant\Tools\SendCustomerTemplate\Offers\AskedOffer;
use App\Domain\Assistant\Tools\SendCustomerTemplate\Offers\HeldOffer;
use App\Domain\Assistant\Tools\SendCustomerTemplate\Offers\LinkedOffer;
use App\Domain\Assistant\Tools\SendCustomerTemplate\Offers\TemplateOffer;
use App\Domain\Assistant\Tools\SendCustomerTemplate\Offers\TemplateOffers;
use App\Domain\Assistant\Tools\ToolOutcome;
use App\Domain\Assistant\Tools\ToolRun;
use App\Domain\Company\Principal\CustomerPersonas;
use App\Domain\Drawer\Records\RecordAddress;
use App\Domain\Proposals\Commands\CustomerReply\Contents\Template\ApprovedTemplates;
use App\Domain\Proposals\Commands\CustomerReply\CustomerReplyCommand;
use App\Domain\Proposals\Proposal;
use App\Domain\Proposals\ProposalStatus;
use App\Domain\Proposals\Types\Approval\ApprovalType;
use App\Domain\Rooms\Outbound\Links\MessageLinkRef;
use App\Domain\Rooms\Outbound\ReachableRoom;
use App\Domain\Rooms\Outbound\Templates\MessageTemplates;
use App\Domain\Rooms\Outbound\Templates\TemplateClaim;
use App\Support\Tenancy\CompanyContext;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use LogicException;

/**
 * Zpráva ze šablony z myšlení složená z volání `send_customer_template` (#227): nabídka z katalogu, ID záznamů
 * k tvrzením, tvrzení ověřená modulem nabídky proti skutečnosti a text vykreslený personou firmy. Totéž skládá
 * provedení, karta „navrhni“ i schválení karty ({@see ApprovedTemplates}): řemeslník schválil text, který viděl,
 * a zpráva odejde, jen když z aktuálních hodnot vyjde stejně. Model dává jen `template_id` a ID záznamů.
 *
 * @phpstan-import-type Focus from DossierSubject
 */
final readonly class TemplateDraft implements ApprovedTemplates
{
    public const string CHANGED = 'Údaj ve schválené zprávě už neplatí.';

    public function __construct(private TemplateOffers $offers, private MessageTemplates $templates, private CustomerPersonas $personas) {}

    /** Nabídka z katalogu podle `template_id` volání, nebo `null` (šablona mimo katalog). */
    public function offer(ToolCall $call): ?TemplateOffer
    {
        $templateId = $call->input['template_id'] ?? null;

        return is_string($templateId) ? $this->offers->find($templateId) : null;
    }

    /**
     * ID záznamů podle druhu tvrzení, nebo `null`, když druhy nejsou přesně ty, které šablona chce, nebo ID nemá tvar
     * UUID ani adresy `druh/uuid` (adresu z `ref` pozorování model posílá tak, jak ji dostal; {@see RecordAddress::idOf()}).
     * Druh adresy se tu nekontroluje: druh tvrzení je jen jméno v `claimKinds()` nabídky a druh adresy k němu
     * žádný modul nenese, takže by to chtělo měnit všechny nabídky. Záznam podle ID ověří až nabídka v `claims()`,
     * adresa jiného druhu tak dál skončí jako záznam, který nabídka nenajde.
     *
     * @return array<string, string>|null
     */
    public function ids(ToolCall $call, TemplateOffer $offer): ?array
    {
        $claims = $call->input['claims'] ?? null;
        $ids = [];
        foreach (is_array($claims) ? $claims : [null] as $claim) {
            $kind = is_array($claim) ? ($claim['kind'] ?? null) : null;
            $given = is_array($claim) ? ($claim['id'] ?? null) : null;
            $id = is_string($given) ? RecordAddress::idOf($given) : null;
            if (! is_string($kind) || $id === null || isset($ids[$kind])) {
                return null;
            }
            $ids[$kind] = $id;
        }
        $wanted = $offer->claimKinds();
        $given = array_keys($ids);
        sort($wanted);
        sort($given);

        return $given === $wanted ? $ids : null;
    }

    /**
     * Ohnisko složky subjektu `$subjectType`/`$subjectId`, nebo `null`, když subjekt mezitím zmizel. Čte ve firmě.
     *
     * @return Focus|null
     */
    public function focus(string $companyId, string $subjectType, string $subjectId): ?array
    {
        return CompanyContext::run($companyId, function () use ($subjectType, $subjectId): ?array {
            try {
                return app(DossierSubjects::class)->get($subjectType)->focus($subjectId);
            } catch (ModelNotFoundException) {
                return null;
            }
        });
    }

    /**
     * Ohnisko subjektu tahu běhu `$run` s místností zákazníka, kam myšlení zahajuje zprávu, nebo `null`, když subjekt
     * zmizel. Zákazník, který ještě nenapsal, ale jde mu napsat na zapsaný kontakt, dostane místnost tady
     * ({@see ReachableRoom::openForSubject()}, #1936, zakladatel 11. 12. 2026: „Ano, stejná pravidla jako vždy
     * (Doporučeno)“); komu napsat nejde, má `room_id` dál `null`. Neprojde-li pak pojistka nebo kontrola, místnost
     * zůstane prázdná a další pokus použije tutéž. Čte ve firmě volajícího.
     *
     * @return Focus|null
     */
    public function reachableFocus(ToolRun $run): ?array
    {
        $turn = $run->turn;
        $focus = $this->focus($turn->companyId, $turn->subjectType, $turn->subjectId);
        if ($focus === null || $focus['room_id'] !== null) {
            return $focus;
        }
        $room = app(ReachableRoom::class)->openForSubject($turn->companyId, $focus['person_id'], $run->idempotencyKey);

        return $room === null ? $focus : [...$focus, 'room_id' => $room];
    }

    /**
     * Tvrzení, odkaz (jen u nabídky s odkazem, {@see LinkedOffer}), text a platnost zprávy ze šablony nabídky `$offer`,
     * nebo proč neodejde (odmítnutí modulu nabídky). Čte ve firmě volajícího.
     *
     * @param  array<string, string>  $ids
     * @param  Focus  $focus
     * @return array{claims: list<TemplateClaim>, link: MessageLinkRef|null, text: string, valid_until: CarbonImmutable|null}|string
     */
    public function compose(string $companyId, TemplateOffer $offer, array $ids, array $focus): array|string
    {
        $claims = $offer->claims($ids, $focus);

        return is_string($claims) ? $claims : $this->rendered($companyId, $offer, $ids, $focus, $claims);
    }

    /**
     * Odkaz, text a platnost zprávy s ověřenými tvrzeními `$claims` ({@see self::compose()}).
     *
     * @param  array<string, string>  $ids
     * @param  Focus  $focus
     * @param  list<TemplateClaim>  $claims
     * @return array{claims: list<TemplateClaim>, link: MessageLinkRef|null, text: string, valid_until: CarbonImmutable|null}|string
     */
    private function rendered(string $companyId, TemplateOffer $offer, array $ids, array $focus, array $claims): array|string
    {
        $link = $offer instanceof LinkedOffer ? $offer->link($ids, $focus) : null;
        if (is_string($link)) {
            return $link;
        }
        $rendered = $this->templates->renderWith($offer->name(), $link, ...$claims);

        return ['claims' => $claims, 'link' => $link, 'text' => $rendered->text($this->personas->of($companyId)), 'valid_until' => $rendered->validUntil()];
    }

    /**
     * Zpráva, která může vzniknout teď ({@see self::compose()}), nabídka ji nedrží ({@see self::held()}) a řemeslník o ní už nerozhoduje ({@see self::asked()}), nebo proč ne.
     * Podržení a otázka až nad platnými tvrzeními: zaplacená faktura je „není co připomínat“ a na cizí záznam se nic neprozradí.
     * Odkaz až po nich: nabídka, kterou zákazník nedostal, odkaz nemá právě proto, že se na ni řemeslníka ptáš (#2522).
     *
     * @param  array<string, string>  $ids
     * @param  Focus  $focus
     * @return array{claims: list<TemplateClaim>, link: MessageLinkRef|null, text: string, valid_until: CarbonImmutable|null}|string
     */
    public function ready(string $companyId, TemplateOffer $offer, array $ids, array $focus): array|string
    {
        $claims = $offer->claims($ids, $focus);

        return is_string($claims) ? $claims : $this->held($offer, $focus) ?? self::asked($offer, $ids) ?? $this->rendered($companyId, $offer, $ids, $focus, $claims);
    }

    /**
     * Na co se řemeslníka k témuž záznamu už ptáš ({@see AskedOffer::waitingQuestion()}), stejnou větou jako výsledek nástroje,
     * který našel čekající kartu; jinak `null`.
     *
     * @param  array<string, string>  $ids
     */
    private static function asked(TemplateOffer $offer, array $ids): ?string
    {
        $question = $offer instanceof AskedOffer ? $offer->waitingQuestion($ids) : null;

        return $question === null ? null : CardInResult::waiting(new ToolOutcome(ProposeDecision::PENDING), $question)->text;
    }

    /** Věta karty se zprávou ze šablony v rodě persony firmy: stejná, ať kartu založí tah, nebo kód. */
    public function question(string $companyId): string
    {
        return $this->personas->of($companyId)->gender->pick(...SendCustomerTemplateTool::CARD);
    }

    /**
     * Proč nabídka `$offer` zprávu teď drží ({@see HeldOffer}), nebo `null`. Čte ve firmě volajícího.
     *
     * @param  Focus  $focus
     */
    public function held(TemplateOffer $offer, array $focus): ?string
    {
        return $offer instanceof HeldOffer ? $offer->held($focus) : null;
    }

    /**
     * Vychází z ohniska karty `$proposalId` ({@see self::cardFocus()}) jiný text, než je na kartě, nebo už žádný? Podržení
     * ({@see HeldOffer}) se sem nepočítá. Ověřuje stejně jako {@see self::refusal()}.
     *
     * @param  array<string, mixed>  $reply
     */
    public function outdated(string $companyId, string $proposalId, array $reply): bool
    {
        return is_string($this->approved($companyId, $proposalId, $reply));
    }

    /**
     * Čekající karty se zprávou z některé ze šablon `$templates` o záznamu `$id` (druh tvrzení `$claim`; bez něj všechny,
     * pro šablonu bez tvrzení), které zastaraly
     * ({@see self::outdated()}): konzument logu, který ví, že se záznam změnil, je stáhne. Ve firmě z kontextu.
     *
     * @param  list<string>  $templates
     * @return Collection<int, Proposal>
     */
    public function outdatedCards(string $companyId, array $templates, ?string $claim = null, ?string $id = null): Collection
    {
        return $this->cards([ProposalStatus::Pending], $templates, $claim, $id)->filter(fn (Proposal $card): bool => $this->outdatedCard($companyId, $card));
    }

    /**
     * Čekající karta se zprávou z některé ze šablon `$templates` o záznamu `$id`, jejíž text z něj pořád platí, nebo `null`:
     * druhá vedle ní nevznikne (#1522, #53). Ve firmě z kontextu.
     *
     * @param  list<string>  $templates
     */
    public function currentCard(string $companyId, array $templates, string $claim, string $id): ?Proposal
    {
        return $this->cards(ProposalStatus::open(), $templates, $claim, $id)->first(fn (Proposal $card): bool => ! $this->outdatedCard($companyId, $card));
    }

    /**
     * @param  list<ProposalStatus>  $statuses
     * @param  list<string>  $templates
     * @return Collection<int, Proposal>
     */
    private function cards(array $statuses, array $templates, ?string $claim, ?string $id): Collection
    {
        return Proposal::query()->where('type', ApprovalType::NAME)->whereIn('status', $statuses)
            ->where('payload->command->type', CustomerReplyCommand::NAME)
            ->whereIn('payload->command->input->reply->template', $templates)
            // ID v kartě ukládá `RecordAddress::idOf()` malými písmeny, stejně jako je čte log z `uuid`.
            ->when($claim !== null, fn (Builder $cards) => $cards->where("payload->command->input->reply->ids->{$claim}", $id))
            ->orderBy('created_at')->get();
    }

    private function outdatedCard(string $companyId, Proposal $card): bool
    {
        /** @var array<string, mixed> $reply dotaz {@see self::cards()} hlídá odpověď se šablonou */
        $reply = data_get($card->payload, 'command.input.reply');

        return $this->outdated($companyId, $card->id, $reply);
    }

    /**
     * Při schválení karty: tvrzení se ověří znovu nad ohniskem karty ({@see self::cardFocus()}) a šablona musí vyjít přesně
     * jako text na kartě. Zmizelý tah, subjekt nebo šablona mimo katalog je změna, zpráva neodejde. Když zákazník mezitím
     * totéž dostal, řekne to důvod nabídky ({@see AskedOffer::supersededSince()}).
     * Platná zpráva, kterou nabídka teď drží ({@see HeldOffer}), neodejde s jejím důvodem.
     */
    public function refusal(string $companyId, string $proposalId, array $reply): ?string
    {
        $approved = $this->approved($companyId, $proposalId, $reply);

        return is_string($approved) ? $approved : CompanyContext::run($companyId, fn (): ?string => $this->held($approved['offer'], $approved['focus']));
    }

    /** Klíč z nabídky (u termínu s jeho ID) a lhůta šablony, stejně jako při provedení (review #1314 S1). */
    public function delivery(string $companyId, string $proposalId, string $key, array $reply): array
    {
        $approved = $this->approved($companyId, $proposalId, $reply);
        if (is_string($approved)) {
            throw new LogicException("Schválená zpráva ze šablony se nedá složit; refusal() ji měl odmítnout: {$approved}");
        }

        return ['key' => $approved['offer']->messageKey($approved['ids'], $key), 'valid_until' => $approved['valid_until']];
    }

    public function jobId(array $reply): ?string
    {
        $template = $reply['template'] ?? null;
        /** @var array<string, string> $ids TemplateReply::validate() hlídá objekt s řetězci */
        $ids = $reply['ids'] ?? [];

        return is_string($template) ? $this->offers->find($template)?->jobId($ids) : null;
    }

    /**
     * Nabídka, ID záznamů, ohnisko a platnost zprávy z odpovědi `$reply` karty `$proposalId`, když z aktuálních hodnot nad
     * ohniskem karty ({@see self::cardFocus()}) vyjde přesně text z karty a týž odkaz; jinak důvod pro řemeslníka: zákazník mezitím
     * totéž dostal ({@see AskedOffer::supersededSince()}), nebo {@see self::CHANGED} (zmizelý tah, subjekt, šablona mimo
     * katalog, tvrzení neplatí, jiný text).
     *
     * @param  array<string, mixed>  $reply
     * @return array{offer: TemplateOffer, ids: array<string, string>, focus: Focus, valid_until: CarbonImmutable|null}|string
     */
    private function approved(string $companyId, string $proposalId, array $reply): array|string
    {
        return CompanyContext::run($companyId, function () use ($companyId, $proposalId, $reply): array|string {
            $template = $reply['template'] ?? null;
            $offer = is_string($template) ? $this->offers->find($template) : null;
            $card = Proposal::query()->find($proposalId, ['id', 'turn_id', 'subject_type', 'subject_id', 'created_at']);
            $focus = $this->cardFocus($companyId, $card);
            if ($offer === null || $card?->created_at === null || $focus === null) {
                return self::CHANGED;
            }
            /** @var array<string, string> $ids TemplateReply::validate() hlídá objekt s řetězci */
            $ids = $reply['ids'] ?? [];
            $superseded = $offer instanceof AskedOffer ? $offer->supersededSince($ids, $card->created_at) : null;
            if ($superseded !== null) {
                return $superseded;
            }
            $draft = $this->compose($companyId, $offer, $ids, $focus);
            if (is_string($draft) || $draft['text'] !== ($reply['text'] ?? null) || $draft['link']?->ref !== data_get($reply, 'link.ref')) {
                return self::CHANGED;
            }

            return ['offer' => $offer, 'ids' => $ids, 'focus' => $focus, 'valid_until' => $draft['valid_until']];
        });
    }

    /**
     * Ohnisko, nad kterým karta `$card` vznikla: subjekt tahu, který ji založil (karta stojí nad místností, i když tah
     * běžel nad zakázkou). Karta bez tahu, kterou založil kód (#1522), a karta z rozhovoru s řemeslníkem, jehož subjekt
     * složku nemá (#53), stojí na subjektu karty. `null`, když karta, tah nebo subjekt zmizel.
     *
     * @return Focus|null
     */
    private function cardFocus(string $companyId, ?Proposal $card): ?array
    {
        $origin = $card?->turn_id === null ? $card : TurnRecord::query()->find($card->turn_id);

        if ($origin instanceof TurnRecord && app(DossierSubjects::class)->find($origin->subject_type) === null) {
            $origin = $card;
        }

        return $origin === null ? null : $this->focus($companyId, $origin->subject_type, $origin->subject_id);
    }
}
