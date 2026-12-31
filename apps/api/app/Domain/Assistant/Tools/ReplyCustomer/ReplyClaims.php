<?php

namespace App\Domain\Assistant\Tools\ReplyCustomer;

use App\Domain\Actions\Actor;
use App\Domain\Actions\Risk\RiskDecision;
use App\Domain\Actions\Risk\RiskPolicy;
use App\Domain\Ai\ToolCall;
use App\Domain\Assistant\AssistantTurn;
use App\Domain\Assistant\Gate\CallTargets;
use App\Domain\Assistant\Gate\Claims\ClaimsStep;
use App\Domain\Assistant\Script\Script;
use App\Domain\Assistant\Script\ScriptContent;
use App\Domain\Assistant\Sources\TurnSources;
use App\Domain\Assistant\Tools\CheckedText\CheckedText;
use App\Domain\Assistant\Tools\Placeholders\ClaimText;
use App\Domain\Assistant\Tools\ReplyCustomer\Claims\AboutRecordedJob;
use App\Domain\Assistant\Tools\ReplyCustomer\Claims\CarriesLink;
use App\Domain\Assistant\Tools\ReplyCustomer\Claims\ClaimKind;
use App\Domain\Assistant\Tools\ReplyCustomer\Claims\ClaimKinds;
use App\Domain\Assistant\Tools\ReplyCustomer\Claims\ExplainsLostSupport;
use App\Domain\Assistant\Tools\ReplyCustomer\Claims\HandsOff;
use App\Domain\Assistant\Tools\ReplyCustomer\Claims\HappenedInTurn;
use App\Domain\Assistant\Tools\ReplyCustomer\Claims\KnownToCustomer;
use App\Domain\Assistant\Tools\ReplyCustomer\Handoff\ReplyHandoff;
use App\Domain\Assistant\Tools\ReplyCustomer\Link\ReplyLink;
use App\Domain\Assistant\Tools\ReplyCustomer\Rechecks\LostSupport\LostSupportRecheck;
use App\Domain\Assistant\Tools\TurnChannel;
use App\Domain\Proposals\Commands\CustomerReply\ApprovedClaims;
use App\Domain\Rooms\RoomCustomer;
use App\Domain\Rooms\RoomMessage;
use App\Domain\Rules\Authorization\TypeAuthorization;
use App\Support\Json\JsonObjects;
use App\Support\Tenancy\CompanyContext;
use Carbon\CarbonImmutable;
use Generator;

/**
 * Tvrzení volání `reply_customer` ověřená proti scénáři firmy tahu: jediné místo, kde se druh
 * tvrzení najde a dá oporu. Čte ho krok brány ({@see ClaimsStep}), nástroj ({@see ReplyCustomerTool})
 * i schválení karty s odpovědí ({@see ApprovedClaims}, #630), aby všichni rozhodovali o týchž
 * tvrzeních. Firma je vždy z tahu nebo z návrhu, nikdy z tvrzení modelu.
 */
final readonly class ReplyClaims implements ApprovedClaims
{
    /** Proč schválená odpověď neodešla: zápis do deníku, řemeslníkovi napíše Bára (`CustomerReplyCommand`). */
    public const string CHANGED = 'Údaj ve schválené odpovědi už neplatí.';

    /** Totéž u odkazu z tvrzení (#1965): odkaz karty není ten, který tvrzení najde teď (review #1971 S1). */
    public const string LINK_CHANGED = 'Odkaz ve schválené odpovědi už nesedí: nabídka nebo zpráva o ní se mezitím změnila.';

    /** Totéž u nedoručené zprávy, která se má poslat znovu ({@see lostSupport()}). TODO(#746): text pro model bez evalu. */
    public const string NO_LONGER_HOLDS = 'Údaj v ní už neplatí.';

    /** Pole uloženého tvrzení s údaji, které text říká ({@see ExplainsLostSupport::stated()}). Model ho neposílá. */
    public const string STATED = 'stated';

    public function __construct(private ClaimKinds $kinds, private Script $script, private RiskPolicy $risk, private TurnSources $sources) {}

    /**
     * Scénář tahu a tvrzení volání v pořadí odpovědi: druh (`null` = druh, který registr nezná)
     * a opora (`null` = tvrzení oporu nemá). Scénář je pro zákazníka místnosti subjektu tahu.
     *
     * @return array{ScriptContent, list<array{claim: array<string, mixed>, kind: ClaimKind|null, support: array<string, mixed>|null}>}
     */
    public function of(ToolCall $call, AssistantTurn $turn): array
    {
        return $this->inRoom($call, $turn, $turn->subjectId);
    }

    /**
     * Totéž pro text do místnosti `$roomId`, kterou dává volající ({@see CheckedText}, #1281): scénář je
     * pro zákazníka té místnosti a kanál `$channel`; bez něj pro kanál vstupu tahu (tah z podnětů ho nemá a dává ho sám).
     *
     * @return array{ScriptContent, list<array{claim: array<string, mixed>, kind: ClaimKind|null, support: array<string, mixed>|null}>}
     */
    public function inRoom(ToolCall $call, AssistantTurn $turn, string $roomId, ?string $channel = null): array
    {
        // Druh smí číst i data firmy mimo scénář (#624), proto běží v kontextu firmy tahu.
        return CompanyContext::run($turn->companyId, function () use ($call, $turn, $roomId, $channel): array {
            [$script, $resolved] = $this->resolved(
                $this->script->forClaims($turn->companyId, RoomCustomer::of($roomId), $channel ?? TurnChannel::of($turn), $turn->startedAt),
                self::internalClaims($call, $this->kinds),
            );

            return [$script, $this->applying($resolved, $turn)];
        });
    }

    /**
     * Předání, které v tahu neplatí ({@see HandsOff::appliesIn()}), a tvrzení, jehož opora se v tahu nestala
     * ({@see HappenedInTurn::happenedIn()}), nemají oporu: nic se neprovede a dál rozhoduje druh jako u každého
     * tvrzení bez opory. Tvrzení, které umí zprávu zastavit ({@see ExplainsLostSupport}), nese dál i údaje, které text říká.
     *
     * @param  list<array{claim: array<string, mixed>, kind: ClaimKind|null, support: array<string, mixed>|null}>  $resolved
     * @return list<array{claim: array<string, mixed>, kind: ClaimKind|null, support: array<string, mixed>|null}>
     */
    private function applying(array $resolved, AssistantTurn $turn): array
    {
        $source = $this->sources->of($turn);
        $applying = [];

        foreach ($resolved as ['claim' => $claim, 'kind' => $kind, 'support' => $support]) {
            $applies = $support === null || (
                (! ($kind instanceof HandsOff) || $kind->appliesIn($source))
                && (! ($kind instanceof HappenedInTurn) || $kind->happenedIn($claim, $turn))
            );
            if ($applies && $support !== null && $kind instanceof ExplainsLostSupport) {
                $claim[self::STATED] = $kind->stated($support);
            }
            $applying[] = ['claim' => $claim, 'kind' => $kind, 'support' => $applies ? $support : null];
        }

        return $applying;
    }

    /**
     * Schválená odpověď z karty (#630): tvrzení ověří znovu nad aktuálním scénářem stejně jako nástroj
     * a text složí z aktuálních frází stejným kontraktem ({@see ClaimText}). Odejde jen beze změny.
     * U tvrzení bez fráze se pozná jen zmizení opory (ADR 0041, #630).
     */
    public function refusal(string $companyId, string $roomId, string $inputId, array $reply): ?string
    {
        return CompanyContext::run($companyId, function () use ($companyId, $roomId, $inputId, $reply): ?string {
            $approval = $this->approvalScript($companyId, $roomId, $inputId);
            if ($approval === null) {
                return null;
            }
            [$script, $resolved] = $this->resolved($approval, JsonObjects::listed($reply['claims'] ?? null));
            $phrases = [];

            foreach ($resolved as ['claim' => $claim, 'kind' => $kind, 'support' => $support]) {
                if ($kind === null || $support === null) {
                    return $kind instanceof ExplainsLostSupport ? $kind->lostSupport($claim, $script) ?? self::CHANGED : self::CHANGED;
                }
                if (! self::sameLink($kind, $claim, $script, $reply)) {
                    return self::LINK_CHANGED;
                }
                $phrases[] = $kind->phrase($claim, $script);
            }
            $draft = $reply['draft'] ?? null;
            $text = new ClaimText(is_string($draft) ? $draft : '', $phrases);

            return $text->violation() === null && $text->rendered() === ($reply['text'] ?? null) ? null : self::CHANGED;
        });
    }

    public function acts(array $claims, ?string $personId): array
    {
        $acts = [];
        foreach ($claims as $claim) {
            $kind = $this->kindOf($claim);
            if ($kind !== null) {
                $targets = self::targets($kind, $claim, CallTargets::concerning($personId));
                $acts[] = app(TypeAuthorization::class)->act($kind->riskType(), $targets->targets, $targets->effect);
            }
        }

        return array_values(array_unique(array_filter($acts), SORT_REGULAR));
    }

    /**
     * Čeho se tvrzení týká: zakázky, kterou zná jeho záznam ({@see AboutRecordedJob}), jinak cíle volání. Čte ve firmě volajícího.
     *
     * @param  array<string, mixed>  $claim
     */
    private static function targets(ClaimKind $kind, array $claim, CallTargets $targets): CallTargets
    {
        $jobId = $kind instanceof AboutRecordedJob ? $kind->jobId($claim) : null;

        return $jobId === null ? $targets : CallTargets::onJob($jobId);
    }

    /**
     * Proč zpráva s tvrzeními `$claims` zákazníkovi místnosti `$roomId` nesmí odejít, i když už jednou prošla (nedošla
     * a posílá se znovu, nebo čeká ve frontě, {@see LostSupportRecheck}), nebo `null`: tvrzení už nemá oporu, nebo údaje, které text říká ({@see STATED}), nejsou dnešní (mezitím odešla nová
     * verze nabídky). Text se neprohledává: „7 000 Kč“ je i v „17 000 Kč“. Tvrzení bez uložených údajů neprojde. Ptá se jen druhů, které umí říct, proč opora zmizela ({@see ExplainsLostSupport}); ostatní tvrzení zprávu nedrží.
     * Čte v kontextu firmy volajícího.
     *
     * @param  list<array<string, mixed>>  $claims  tvrzení uložená u zprávy
     */
    public function lostSupport(string $companyId, string $roomId, string $channel, array $claims): ?string
    {
        foreach ($this->losing($companyId, $roomId, $channel, $claims) as [$claim, $kind, $script]) {
            return $kind->lostSupport($claim, $script) ?? self::NO_LONGER_HOLDS;
        }

        return null;
    }

    /**
     * Která z tvrzení `$claims` zprávu drží; parametry a pravidlo viz {@see lostSupport()}.
     *
     * @param  list<array<string, mixed>>  $claims
     * @return list<array<string, mixed>>
     */
    public function lost(string $companyId, string $roomId, string $channel, array $claims): array
    {
        return array_column(iterator_to_array($this->losing($companyId, $roomId, $channel, $claims), false), 0);
    }

    /**
     * Tvrzení, která zprávu drží, s druhem a scénářem; čte se jen tolik, kolik volající potřebuje.
     *
     * @param  list<array<string, mixed>>  $claims
     * @return Generator<int, array{array<string, mixed>, ExplainsLostSupport, ScriptContent}>
     */
    private function losing(string $companyId, string $roomId, string $channel, array $claims): Generator
    {
        $script = null;
        foreach ($claims as $claim) {
            $kind = $this->kindOf($claim);
            if (! $kind instanceof ExplainsLostSupport) {
                continue;
            }
            // Scénář se čte, až když ho některé tvrzení potřebuje: ptá se i dispečer u každé zprávy s tvrzeními.
            $script ??= $this->script->forApproval($companyId, RoomCustomer::of($roomId), $channel, CarbonImmutable::now());
            $support = $kind->support($claim, $script);
            $stated = $claim[self::STATED] ?? null;
            if ($support === null || ! is_array($stated) || ! $kind->stillStated($stated, $support)) {
                yield [$claim, $kind, $script];
            }
        }
    }

    /**
     * Nese karta (`link`, {@see ReplyLink::card()}) týž odkaz, který tvrzení s odkazem najde teď? Nová verze nabídky,
     * odvolaný odkaz nebo nabídka jiné zakázky ne. Tvrzení bez odkazu se netýká; podle druhu se nevětví.
     *
     * @param  array<string, mixed>  $claim
     * @param  array<string, mixed>  $reply
     */
    private static function sameLink(ClaimKind $kind, array $claim, ScriptContent $script, array $reply): bool
    {
        if (! $kind instanceof CarriesLink) {
            return true;
        }
        $now = $kind->link($claim, $script);
        $card = is_array($reply['link'] ?? null) ? $reply['link'] : [];

        return $now !== null && $now->kind === ($card['kind'] ?? null) && $now->ref === ($card['ref'] ?? null);
    }

    /** Scénář schválení pro kanál zprávy `$inputId`; `null`, když zpráva zmizela. Čte v kontextu firmy volajícího. */
    private function approvalScript(string $companyId, string $roomId, string $inputId): ?ScriptContent
    {
        $channel = RoomMessage::query()->whereKey($inputId)->value('channel');

        return is_string($channel) ? $this->script->forApproval($companyId, RoomCustomer::of($roomId), $channel, CarbonImmutable::now()) : null;
    }

    /**
     * Nejpřísnější rozhodnutí tříd rizika druhů tvrzení ({@see ClaimKind::riskType()}) za aktéra
     * nad cíli volání `$targets`, u tvrzení o záznamu se zakázkou nad ní; `null` = žádné tvrzení, některé bez opory (o odpovědi pak rozhodne nástroj), nebo
     * jen údaje, které zákazník zná ({@see KnownToCustomer}, #1990: odejde sama). Zadržené předání rozhoduje samo.
     *
     * @param  list<array{claim: array<string, mixed>, kind: ClaimKind|null, support: array<string, mixed>|null}>  $resolved  z {@see of()}
     */
    public function decision(array $resolved, Actor $actor, CallTargets $targets): ?RiskDecision
    {
        $strictest = null;

        foreach ($this->withheld($resolved) ?: $resolved as ['claim' => $claim, 'kind' => $kind, 'support' => $support]) {
            if ($kind === null || $support === null) {
                return null;
            }
            if ($this->known($kind, $claim, $support, $actor)) {
                continue;
            }
            $about = $actor->companyId === null ? $targets : CompanyContext::run($actor->companyId, fn (): CallTargets => self::targets($kind, $claim, $targets));
            $decision = $this->risk->decideFor($actor, $kind->riskType(), $about->targets, $about->effect);
            $strictest = $strictest === null || $decision->stricterThan($strictest) ? $decision : $strictest;
        }

        return $strictest;
    }

    /**
     * Zná zákazník údaj tvrzení ({@see KnownToCustomer})? Modul druhu čte data firmy aktéra; aktér bez firmy nic nezná.
     *
     * @param  array<string, mixed>  $claim
     * @param  array<string, mixed>  $support
     */
    private function known(ClaimKind $kind, array $claim, array $support, Actor $actor): bool
    {
        return $kind instanceof KnownToCustomer && $actor->companyId !== null
            && CompanyContext::run($actor->companyId, fn (): bool => $kind->known($claim, $support));
    }

    /**
     * Předání s oporou, u kterých zákazník dostane jen šablonu ({@see HandsOff::withholdsReply()}, #64): text Báry
     * nikam nejde, takže o odpovědi rozhodují jen ona.
     *
     * @param  list<array{claim: array<string, mixed>, kind: ClaimKind|null, support: array<string, mixed>|null}>  $resolved  z {@see of()}
     * @return list<array{claim: array<string, mixed>, kind: ClaimKind|null, support: array<string, mixed>|null}>
     */
    public function withheld(array $resolved): array
    {
        return array_values(array_filter($resolved, fn (array $item): bool => $item['kind'] instanceof HandsOff && $item['support'] !== null && $item['kind']->withholdsReply($item['claim'])));
    }

    /** Nechává Bára v odpovědi něco na řemeslníkovi? Bez čtení scénáře, ptá se jen na druh. */
    public function offersHandoff(ToolCall $call): bool
    {
        return array_any(self::claims($call), fn (array $claim): bool => $this->kindOf($claim) instanceof HandsOff);
    }

    /**
     * Stačí místo předání z téhle odpovědi otázka, kterou tah už položil? Rozhoduje modul druhu; když odpověď
     * nese předání, které text Báry zadrží, jen ono: předává se právě to ({@see withheld()}).
     */
    public function questionSuffices(ToolCall $call): bool
    {
        $handoffs = [];
        foreach (self::internalClaims($call, $this->kinds) as $claim) {
            $kind = $this->kindOf($claim);
            $handoffs = $kind instanceof HandsOff ? [...$handoffs, [$claim, $kind]] : $handoffs;
        }
        $withheld = array_filter($handoffs, fn (array $item): bool => $item[1]->withholdsReply($item[0]));

        return array_any($withheld ?: $handoffs, fn (array $item): bool => $item[1]->questionSuffices($item[0]));
    }

    /**
     * O čem má řemeslník rozhodnout, když Bára v odpovědi věc nechává na něm: témata tvrzení
     * {@see HandsOff} s oporou. Na jednu zprávu zákazníka jedna karta (zakladatel 13. 12. 2026: „Jedna karta na zprávu
     * (Doporučeno)“, ruší „Cena na kartu, sleva otazkou“): odpověď, která by šla na kartu, se předá jen otázkou a Bára
     * odpoví vcelku, až to ví ({@see ReplyHandoff::handedOff()}).
     *
     * @param  list<array{claim: array<string, mixed>, kind: ClaimKind|null, support: array<string, mixed>|null}>  $resolved  z {@see of()}
     * @return list<array<string, mixed>>
     */
    public function handoffs(array $resolved): array
    {
        $topics = [];

        foreach ($resolved as ['claim' => $claim, 'kind' => $kind, 'support' => $support]) {
            if ($kind instanceof HandsOff && $support !== null) {
                $topics[] = $kind->topic($claim, $support);
            }
        }

        return $topics;
    }

    /**
     * Tvrzení, jak je poslal model (tvar hlídá strict schéma nástroje). Pořadí drží čísla `{claim:n}`,
     * proto se nic nevynechá: co není objekt, je tvrzení bez druhu. Pro oporu zákaznických tvrzení
     * použij {@see internalClaims()}.
     *
     * @return list<array<string, mixed>>
     */
    public static function claims(ToolCall $call): array
    {
        return JsonObjects::listed($call->input['claims'] ?? null);
    }

    /**
     * Tvrzení odpovědi v interním tvaru pro oporu, fráze a uložené zprávy či karty.
     *
     * @return list<array<string, mixed>>
     */
    public static function internalClaims(ToolCall $call, ClaimKinds $kinds): array
    {
        return array_map($kinds->internalClaim(...), self::claims($call));
    }

    /**
     * Druh a opora každého tvrzení nad scénářem `$script`; podle druhu se nevětví.
     *
     * @param  list<array<string, mixed>>  $claims
     * @return array{ScriptContent, list<array{claim: array<string, mixed>, kind: ClaimKind|null, support: array<string, mixed>|null}>}
     */
    private function resolved(ScriptContent $script, array $claims): array
    {
        $resolved = [];

        foreach ($claims as $claim) {
            $kind = $this->kindOf($claim);
            $resolved[] = ['claim' => $claim, 'kind' => $kind, 'support' => $kind?->support($claim, $script)];
        }

        return [$script, $resolved];
    }

    /** @param  array<string, mixed>  $claim */
    private function kindOf(array $claim): ?ClaimKind
    {
        $name = $claim['kind'] ?? null;

        return is_string($name) ? $this->kinds->find($name) : null;
    }
}
