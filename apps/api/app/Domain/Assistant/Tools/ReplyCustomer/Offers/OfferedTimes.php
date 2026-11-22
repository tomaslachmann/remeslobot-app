<?php

namespace App\Domain\Assistant\Tools\ReplyCustomer\Offers;

use App\Domain\Actions\Actions;
use App\Domain\Actions\Actor;
use App\Domain\Actions\Result;
use App\Domain\Appointments\Offers\RecordTimeOffers;
use App\Domain\Assistant\AssistantTurn;
use App\Domain\Assistant\Script\Script;
use App\Domain\Assistant\Script\ScriptContent;
use App\Domain\Assistant\Tools\ReplyCustomer\Claims\OffersTime;
use App\Domain\Assistant\Tools\ReplyCustomer\ReplyClaims;
use App\Domain\Assistant\Tools\TurnChannel;
use App\Domain\Rooms\RoomCustomer;
use App\Support\Json\JsonObjects;
use App\Support\Tenancy\CompanyContext;
use Carbon\CarbonImmutable;
use Closure;
use RuntimeException;

/**
 * Časy, které odpověď zákazníkovi nabídla, si firma zapamatuje (#714): z odpovědi tahu i ze schválené karty.
 * Tvrzení ověří {@see ReplyClaims} nad scénářem, jako všude jinde; tady je jen zápis.
 */
final readonly class OfferedTimes
{
    public function __construct(private ReplyClaims $claims, private Script $script) {}

    /**
     * Odpověď z tahu přijatá odchozími zprávami (`$sent`).
     * TODO(#1281): místnost subjektu a kanál vstupu tahu; tvrzení z myšlení (A4) je musí dát jako `CheckedTextScope`.
     *
     * @param  list<array<string, mixed>>  $claims
     */
    public function ofTurn(AssistantTurn $turn, array $claims, Result $sent, string $idempotencyKey): void
    {
        $this->record($turn->companyId, $turn->subjectId, $claims, $sent, $idempotencyKey, $turn->startedAt, fn (): ScriptContent => $this->script->for($turn->companyId, RoomCustomer::of($turn->subjectId), TurnChannel::of($turn), $turn->startedAt));
    }

    /**
     * Schválená odpověď z karty nad scénářem schválení.
     *
     * @param  array<string, mixed>  $reply
     */
    public function ofApproval(string $companyId, string $roomId, string $inputId, array $reply, Result $sent, string $idempotencyKey, CarbonImmutable $offeredAt): void
    {
        $this->record($companyId, $roomId, JsonObjects::listed($reply['claims'] ?? null), $sent, $idempotencyKey, $offeredAt, fn (): ?ScriptContent => $this->claims->approvalScript($companyId, $roomId, $inputId));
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
        if (! $sent->ok() || $sent->replayed || ! array_any($claims, fn (array $claim): bool => $this->claims->kindOf($claim) instanceof OffersTime)) {
            return;
        }
        $messageId = $sent->data['message_id'] ?? null;
        CompanyContext::run($companyId, function () use ($companyId, $roomId, $claims, $idempotencyKey, $offeredAt, $scriptOf, $messageId): void {
            $personId = RoomCustomer::of($roomId);
            $current = $scriptOf();
            if ($current === null) {
                return;
            }
            [$script, $resolved] = $this->claims->resolved($current, $claims);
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
}
