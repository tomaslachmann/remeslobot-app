<?php

namespace App\Domain\Assistant\Tools\ResendJudgment\Resend;

use App\Domain\Actions\Actions;
use App\Domain\Actions\Result;
use App\Domain\Ai\Tool;
use App\Domain\Ai\ToolCall;
use App\Domain\Assistant\AssistantMode;
use App\Domain\Assistant\AssistantTurn;
use App\Domain\Assistant\Context\Dossier\OpenItems\Resends\ResendItems;
use App\Domain\Assistant\Tools\ConditionalOffer;
use App\Domain\Assistant\Tools\Deferral;
use App\Domain\Assistant\Tools\HardCap\HardCapReached;
use App\Domain\Assistant\Tools\Outcome\ToolNotice;
use App\Domain\Assistant\Tools\ResendJudgment\JudgedMessages;
use App\Domain\Assistant\Tools\ToolOutcome;
use App\Domain\Assistant\Tools\ToolRun;
use App\Domain\Company\Persona\AssistantPersonas;
use App\Domain\Rooms\Outbound\Actions\RequeueJudgedMessage;
use App\Domain\Rooms\Outbound\Dispatch\DispatchMessage;
use App\Support\Tenancy\CompanyContext;

/**
 * Úsudek „poslat“ nad „Poslat znovu?“, když zákazník mezitím napsal (#199, cesta 1; zakladatel 3. 11. 2026: „zalezi
 * co napsal“): `resend_message(message_id)`. Jestli zpráva po tom, co zákazník napsal, pořád dává smysl, posoudí model
 * (ADR 0041); kód jen hlídá, že nad zprávou úsudek čeká ({@see JudgedMessages}). Zpráva se zařadí jako nový pokus
 * bez okna na vrácení ({@see RequeueJudgedMessage}); tiché hodiny, zeď a stropy platí při převzetí dál.
 *
 * Nad tvrdým stropem útraty myslící tah nepředá #36 žádnou zprávu zákazníkovi (zakladatel u #196): tahu, který začne
 * nad ním, se nástroj nenabízí ({@see offered()}), a tahu, který ho přejde uprostřed, provedení odmítne. Obojí je
 * jedna kontrola ({@see HardCapReached}). Výsledek nese schválenou kartu, takže tah, který jen poslal zprávu, zapíše
 * `acted` k ní.
 *
 * S povolenou oblastí („proveď a oznam“) dostane řemeslník oznámení z výsledku (`notice`), jako u sousedních nástrojů
 * téže třídy rizika; bez povolení se oznámení nezakládá.
 *
 * TODO(#746): popis nástroje a výsledky jsou nový text pro model; eval případ 1 („nic mi nepřišlo“ → poslat) chybí.
 */
final readonly class ResendMessageTool implements ConditionalOffer
{
    public const string NAME = 'resend_message';

    public const string RESENT = 'Zpráva je znovu zařazená k odeslání jako nový pokus; odejde, jakmile to dovolí tiché hodiny a stropy. Tím jsi o ní rozhodla.';

    public const string OVER_CAP = 'Útrata firmy dnes přešla tvrdý strop: zákazníkovi z přemýšlení nic neposíláš a zpráva zůstala neodeslaná. Řekni to řemeslníkovi (notify_tradesman), nebo mlč.';

    private const string DESCRIPTION = 'Pošli znovu zprávu, kterou řemeslník schválil „Poslat znovu?“, ale zákazník mezitím napsal (ve složce v '.ResendItems::NAME.'). '
        .'Zavolej, když podle toho, co zákazník napsal, zpráva pořád dává smysl (třeba píše, že mu nic nepřišlo). '
        .'Když už ji nepotřebuje, nepošli ji (withdraw_message). Na jeho novou zprávu neodpovídej, odpoví mu rozhovor se zákazníkem.';

    public function __construct(private JudgedMessages $messages) {}

    public function name(): string
    {
        return self::NAME;
    }

    public function definition(): Tool
    {
        return new Tool(self::NAME, self::DESCRIPTION, json_encode([
            'type' => 'object',
            'properties' => ['message_id' => ['type' => 'string', 'description' => 'message_id zprávy z '.ResendItems::NAME.'.']],
            'required' => ['message_id'],
        ], JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE));
    }

    /** Úkon, o kterém řemeslník už rozhodl (ADR 0041, #1083): třída rizika akce, žádná další karta. */
    public function riskType(): string
    {
        return RequeueJudgedMessage::class;
    }

    public function person(ToolCall $call, AssistantTurn $turn): ?string
    {
        return $this->messages->person($turn);
    }

    public function defer(ToolCall $call, ToolRun $run): ?Deferral
    {
        return null;
    }

    /** Nad tvrdým stropem útraty se tahu nenabízí (zakladatel u #196); pod ním ano. */
    public function offered(AssistantTurn $turn): bool
    {
        return ! HardCapReached::for($turn);
    }

    /** Jen Hlídač: úsudek vzniká v myšlení nad místností. */
    public function modes(): array
    {
        return [AssistantMode::Watcher];
    }

    /** Obnovený tah vezme výsledek pod klíčem volání: úsudek už nečeká, protože ho volání uzavřelo. */
    public function run(ToolCall $call, ToolRun $run): ToolOutcome
    {
        $actions = app(Actions::class);
        $result = $actions->completed($run->actor(), RequeueJudgedMessage::class, $run->idempotencyKey) ?? $this->resend($call, $run, $actions);
        if ($result instanceof ToolOutcome) {
            return $result;
        }
        $proposalId = $result->data['proposal_id'] ?? null;

        return $result->ok()
            ? new ToolOutcome(
                self::RESENT,
                actionInvocationId: DispatchMessage::afterQueued($run->turn->companyId, $result)->invocationId,
                proposalId: is_string($proposalId) ? $proposalId : null,
                notice: new ToolNotice($this->notice($run->turn->companyId)),
            )
            : ToolOutcome::fromAction($result, (string) $result->reason);
    }

    /** Co řemeslník uslyší, když parťák zprávu zařadil bez ptaní (povolená oblast); o doručení nic netvrdí (tiché hodiny). */
    private function notice(string $companyId): string
    {
        $gender = CompanyContext::run($companyId, fn () => app(AssistantPersonas::class)->of($companyId)->gender);

        return 'Zákazník mezitím napsal; podle toho, co napsal, jsem mu tu zprávu znovu '.$gender->pick('zařadila', 'zařadil').' k odeslání.';
    }

    private function resend(ToolCall $call, ToolRun $run, Actions $actions): Result|ToolOutcome
    {
        $turn = $run->turn;
        $judged = $this->messages->find($turn, $call->input['message_id'] ?? null);
        if ($judged === null) {
            return ToolOutcome::error(JudgedMessages::NOT_PENDING);
        }
        if (HardCapReached::for($turn)) {
            return ToolOutcome::error(self::OVER_CAP);
        }

        return $actions->run($run->actor(), new RequeueJudgedMessage($judged['message_id'], $turn->startedAt->toIso8601ZuluString('microsecond')), $run->idempotencyKey);
    }
}
