<?php

namespace App\Domain\Assistant\Tools\ReplyCustomer;

use App\Domain\Actions\Actions;
use App\Domain\Actions\Actor;
use App\Domain\Actions\Result;
use App\Domain\Actions\Risk\RiskDecision;
use App\Domain\Actions\Risk\RiskPolicy;
use App\Domain\Ai\ToolCall;
use App\Domain\Appointments\Offers\RecordTimeOffers;
use App\Domain\Assistant\AssistantTurn;
use App\Domain\Assistant\Gate\Claims\ClaimsStep;
use App\Domain\Assistant\Script\Script;
use App\Domain\Assistant\Script\ScriptContent;
use App\Domain\Assistant\Sources\TurnSources;
use App\Domain\Assistant\Tools\CheckedText\CheckedText;
use App\Domain\Assistant\Tools\Placeholders\ClaimText;
use App\Domain\Assistant\Tools\ReplyCustomer\Claims\ClaimKind;
use App\Domain\Assistant\Tools\ReplyCustomer\Claims\ClaimKinds;
use App\Domain\Assistant\Tools\ReplyCustomer\Claims\HandsOff;
use App\Domain\Assistant\Tools\ReplyCustomer\Claims\HappenedInTurn;
use App\Domain\Assistant\Tools\ReplyCustomer\Claims\OffersTime;
use App\Domain\Assistant\Tools\TurnChannel;
use App\Domain\Proposals\Commands\CustomerReply\ApprovedClaims;
use App\Domain\Rooms\RoomCustomer;
use App\Domain\Rooms\RoomMessage;
use App\Support\Json\JsonObjects;
use App\Support\Tenancy\CompanyContext;
use Carbon\CarbonImmutable;
use Closure;
use RuntimeException;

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
                $this->script->for($turn->companyId, RoomCustomer::of($roomId), $channel ?? TurnChannel::of($turn), $turn->startedAt),
                self::claims($call),
            );

            return [$script, $this->applying($resolved, $turn)];
        });
    }

    /**
     * Předání, které v tahu neplatí ({@see HandsOff::appliesIn()}), a tvrzení, jehož opora se v tahu nestala
     * ({@see HappenedInTurn::happenedIn()}), nemají oporu: nic se neprovede a dál rozhoduje druh jako u každého
     * tvrzení bez opory.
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
                    return self::CHANGED;
                }
                $phrases[] = $kind->phrase($claim, $script);
            }
            $draft = $reply['draft'] ?? null;
            $text = new ClaimText(is_string($draft) ? $draft : '', $phrases);

            return $text->violation() === null && $text->rendered() === ($reply['text'] ?? null) ? null : self::CHANGED;
        });
    }

    /**
     * Odpověď z tahu přijatá odchozími zprávami (`$sent`): časy, které nabídla, si firma zapamatuje (#714).
     * TODO(#1281): místnost subjektu a kanál vstupu tahu; tvrzení z myšlení (A4) je musí dát jako `CheckedTextScope`.
     *
     * @param  list<array<string, mixed>>  $claims
     */
    public function recordOffers(AssistantTurn $turn, array $claims, Result $sent, string $idempotencyKey): void
    {
        $this->record($turn->companyId, $turn->subjectId, $claims, $sent, $idempotencyKey, $turn->startedAt, fn (): ScriptContent => $this->script->for($turn->companyId, RoomCustomer::of($turn->subjectId), TurnChannel::of($turn), $turn->startedAt));
    }

    public function recordApprovedOffers(string $companyId, string $roomId, string $inputId, array $reply, Result $sent, string $idempotencyKey, CarbonImmutable $offeredAt): void
    {
        $this->record($companyId, $roomId, JsonObjects::listed($reply['claims'] ?? null), $sent, $idempotencyKey, $offeredAt, fn (): ?ScriptContent => $this->approvalScript($companyId, $roomId, $inputId));
    }

    /** Scénář schválení pro kanál zprávy `$inputId`; `null`, když zpráva zmizela. Čte v kontextu firmy volajícího. */
    private function approvalScript(string $companyId, string $roomId, string $inputId): ?ScriptContent
    {
        $channel = RoomMessage::query()->whereKey($inputId)->value('channel');

        return is_string($channel) ? $this->script->forApproval($companyId, RoomCustomer::of($roomId), $channel, CarbonImmutable::now()) : null;
    }

    /**
     * Zapíše časy tvrzení {@see OffersTime} ze zprávy, kterou odchozí zprávy přijaly. Přehraná zpráva ani
     * odmítnutá nic nezapisuje; podle druhu se nevětví. Scénář se kvůli tomu čte, jen když odpověď čas nabízí.
     *
     * @param  list<array<string, mixed>>  $claims
     * @param  CarbonImmutable  $offeredAt  chvíle, kdy čas prošel lhůtou při sestavení nabídky
     * @param  Closure(): ?ScriptContent  $scriptOf
     */
    private function record(string $companyId, string $roomId, array $claims, Result $sent, string $idempotencyKey, CarbonImmutable $offeredAt, Closure $scriptOf): void
    {
        if (! $sent->ok() || $sent->replayed || ! array_any($claims, fn (array $claim): bool => $this->kindOf($claim) instanceof OffersTime)) {
            return;
        }
        $messageId = $sent->data['message_id'] ?? null;
        CompanyContext::run($companyId, function () use ($companyId, $roomId, $claims, $idempotencyKey, $offeredAt, $scriptOf, $messageId): void {
            $personId = RoomCustomer::of($roomId);
            $current = $scriptOf();
            if ($current === null) {
                return;
            }
            [$script, $resolved] = $this->resolved($current, $claims);
            $offers = [];
            foreach ($resolved as ['claim' => $claim, 'kind' => $kind, 'support' => $support]) {
                if ($kind instanceof OffersTime && $support !== null) {
                    $offers = [...$offers, ...$kind->offeredTimes($claim, $script)];
                }
            }
            if ($personId === null || ! is_string($messageId) || $offers === []) {
                return;
            }
            $recorded = app(Actions::class)->run(Actor::system($companyId), new RecordTimeOffers($personId, $messageId, $offeredAt->toIso8601String(), array_map(fn (array $offer): array => [
                'worker_user_id' => $offer['worker_user_id'],
                'kind' => $offer['kind']->value,
                'starts_at' => $offer['during']->start->toIso8601String(),
                'ends_at' => $offer['during']->end->toIso8601String(),
            ], $offers)), $idempotencyKey);
            if (! $recorded->ok()) {
                throw new RuntimeException("Nabídnuté časy se nezapsaly: {$recorded->reason}");
            }
        });
    }

    /**
     * Nejpřísnější rozhodnutí tříd rizika druhů tvrzení ({@see ClaimKind::riskType()}) za aktéra
     * v rozsahu zákazníka `$personId`; `null` = žádné tvrzení, nebo některé bez opory (o odpovědi
     * pak rozhodne nástroj podle druhu). Zadržené předání ({@see withheld()}) rozhoduje samo. Podle druhu se nevětví.
     *
     * @param  list<array{claim: array<string, mixed>, kind: ClaimKind|null, support: array<string, mixed>|null}>  $resolved  z {@see of()}
     */
    public function decision(array $resolved, Actor $actor, ?string $personId): ?RiskDecision
    {
        $strictest = null;

        foreach ($this->withheld($resolved) ?: $resolved as ['kind' => $kind, 'support' => $support]) {
            if ($kind === null || $support === null) {
                return null;
            }
            $decision = $this->risk->decide($actor, $kind->riskType(), $personId);
            $strictest = $strictest === null || $decision->stricterThan($strictest) ? $decision : $strictest;
        }

        return $strictest;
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

    /** Stačí místo předání z téhle odpovědi otázka, kterou tah už položil? Rozhoduje modul druhu. */
    public function questionSuffices(ToolCall $call): bool
    {
        return array_any(self::claims($call), fn (array $claim): bool => ($kind = $this->kindOf($claim)) instanceof HandsOff && $kind->questionSuffices($claim));
    }

    /**
     * O čem má řemeslník rozhodnout, když Bára v odpovědi věc nechává na něm: témata tvrzení
     * {@see HandsOff} s oporou. Předání nepřebíjí ostatní tvrzení: cena jde dál na kartu a otázka
     * vzniká vedle ní (zakladatel 8. 11. 2026: „Cena na kartu, sleva otazkou (Recommended)“).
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
     * proto se nic nevynechá: co není objekt, je tvrzení bez druhu.
     *
     * @return list<array<string, mixed>>
     */
    public static function claims(ToolCall $call): array
    {
        return JsonObjects::listed($call->input['claims'] ?? null);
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

        // Druh strany řemeslníka (`ForTradesman`) odpověď zákazníkovi nezná, ani když ho model pošle.
        return is_string($name) ? $this->kinds->onSide($name, tradesman: false) : null;
    }
}
