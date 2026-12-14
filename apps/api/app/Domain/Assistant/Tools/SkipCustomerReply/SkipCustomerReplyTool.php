<?php

namespace App\Domain\Assistant\Tools\SkipCustomerReply;

use App\Domain\Actions\Risk\Free\Free;
use App\Domain\Ai\Canonical\UnsupportedFormatVersion;
use App\Domain\Ai\Tool;
use App\Domain\Ai\ToolCall;
use App\Domain\Assistant\AssistantMode;
use App\Domain\Assistant\AssistantTurn;
use App\Domain\Assistant\Internal\TurnFollowUps;
use App\Domain\Assistant\Internal\TurnJournal;
use App\Domain\Assistant\Internal\TurnRestore;
use App\Domain\Assistant\Sources\TurnSource;
use App\Domain\Assistant\Sources\TurnSources;
use App\Domain\Assistant\Tools\Deferral;
use App\Domain\Assistant\Tools\SkipCustomerReply\Undelivered\UndeliveredSkips;
use App\Domain\Assistant\Tools\ToolOutcome;
use App\Domain\Assistant\Tools\ToolRun;
use App\Domain\Assistant\Tools\TurnTool;
use App\Domain\Events\EventLog;
use App\Domain\Proposals\Events\ProposalAnswered;
use App\Domain\Proposals\Proposal;
use App\Domain\Proposals\TurnKey;
use App\Domain\Rooms\Outbound\CustomerOutbox;
use App\Domain\Rooms\RoomRedirect;
use App\Support\Tenancy\CompanyContext;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use InvalidArgumentException;

/**
 * Řemeslník Báře řekl, ať zákazníkovi nic nepíše (#827 B1, rozhodnutí manažera k review #829, precedens
 * zakladatele 8. 11. 2026 u `close_handoff`: „Respektovat (Recommended)“): `skip_customer_reply()` ukončí
 * navazující tah bez zprávy zákazníkovi a bez předání. Jestli to řemeslník chce, posoudí Bára z jeho slov,
 * kód je nečte (ADR 0041). Stejně skončí navazující tah, jehož odpověď už zákazníkovi odešla s jinou zprávou (#1993, `in_flight`).
 * Důvod říká argument `reason` ({@see self::DECLINED}, {@see self::ALREADY_SENT}). Že odpověď odešla, nestojí jen na úsudku
 * modelu (rozhodnutí orchestrátora k review #2003 S1): projde, jen když od odpovědi řemeslníka zákazníkovi v místnosti
 * odešla nebo odchází zpráva, která neskončila jako stažená, nedoručená ani vzatá zpět ({@see CustomerOutbox::sentSince()});
 * jinak nástroj odmítne ({@see self::NOT_SENT}) a Bára odpoví přes `reply_customer`. Když ta zpráva později nedojde,
 * řemeslník dostane předání ({@see UndeliveredSkips}).
 *
 * Projde jen v navazujícím tahu ({@see TurnSource::followsUp()}); v tahu nad
 * zprávou zákazníka by zákazník zůstal bez odpovědi, tam ho nástroj odmítne. Tah, který ho použil, je
 * vyřízený ({@see self::skipped()}). Když Bára neodpoví ani ho nepoužije, záloha zůstává: předání se neztratí.
 * Nic nezapisuje ani neposílá, třída rizika je čtení (značka `Free`).
 *
 * TODO(#746): eval sada zatím neumí navazující tah; chybí v ní případ „nic mu nepiš“ a „Ne“ k nástroji
 * `skip_customer_reply` a odpovědi na kartu (#827).
 */
final readonly class SkipCustomerReplyTool implements Free, TurnTool
{
    public const string NAME = 'skip_customer_reply';

    /** Řemeslník nechce, aby se to zákazník od Báry dozvěděl. */
    public const string DECLINED = 'tradesman_declined';

    /** Odpověď řemeslníka zákazníkovi už odešla v dřívější zprávě. */
    public const string ALREADY_SENT = 'already_sent';

    private const string DESCRIPTION = 'Jen u vstupu from tradesman_answer: zavolej, když řemeslník nechce, aby se to zákazník od tebe dozvěděl '
        .'(třeba ozve se mu sám), nebo když už mu to odešlo v dřívější zprávě. Zákazníkovi nic nepošleš a tím končíš. Jinak odpověz přes reply_customer.';

    private const string REASON = 'Proč zákazníkovi nic nepíšeš: tradesman_declined = řemeslník nechce, aby se to od tebe dozvěděl; '
        .'already_sent = už mu to odešlo v dřívější zprávě.';

    public const string SKIPPED = 'Zákazníkovi nic nepíšeš.';

    public const string NOT_SENT = 'Od odpovědi řemeslníka zákazníkovi žádná zpráva neodešla ani neodchází, takže to ještě neví. Napiš mu to přes reply_customer.';

    public const string NOT_HERE = 'Tohle jde jen, když předáváš, co řekl řemeslník. Zákazník čeká na odpověď: odpověz mu, nebo se zeptej řemeslníka.';

    public function __construct(private TurnJournal $journal, private TurnFollowUps $followUps, private CustomerOutbox $outbox, private EventLog $events) {}

    public function name(): string
    {
        return self::NAME;
    }

    public function definition(): Tool
    {
        return new Tool(self::NAME, self::DESCRIPTION, json_encode([
            'type' => 'object',
            'properties' => ['reason' => ['type' => 'string', 'enum' => [self::DECLINED, self::ALREADY_SENT], 'description' => self::REASON]],
            'required' => ['reason'],
        ], JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE));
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
        // Zdroje tahu až tady: jejich graf vede zpět ke katalogu nástrojů a v konstruktoru by vznikl cyklus.
        if (! app(TurnSources::class)->of($run->turn)->followsUp()) {
            return ToolOutcome::error(self::NOT_HERE);
        }
        if (self::reason($call) === self::ALREADY_SENT && ! $this->sent($run->turn)) {
            return ToolOutcome::error(self::NOT_SENT);
        }

        return new ToolOutcome(self::SKIPPED, endsTurn: true);
    }

    /**
     * Odešla zákazníkovi od odpovědi řemeslníka na kartu tahu `$turn` zpráva, která pořád platí? Tah bez karty nebo odpovědi
     * nic nedokládá. Jedna definice pro nástroj i pro předání po pozdějším nedoručení ({@see UndeliveredSkips}).
     */
    public function sent(AssistantTurn $turn): bool
    {
        $cardId = $this->followUps->of($turn);

        return $cardId !== null && CompanyContext::run($turn->companyId, function () use ($turn, $cardId): bool {
            // Čas události s mikrosekundami; `answered_at` má jen sekundy a vzal by i zprávu z téže sekundy před odpovědí.
            $answered = $this->events->latest(ProposalAnswered::class, $cardId)->occurredAt ?? Proposal::query()->find($cardId)?->answered_at;

            return $answered !== null && $this->outbox->sentSince(RoomRedirect::resolve($turn->subjectId)->id, $answered);
        });
    }

    /**
     * Důvod, se kterým nástroj v tahu `$turn` prošel, z uloženého volání modelu; `null` = neprošel. Volání, které nejde
     * obnovit, bere jako {@see self::ALREADY_SENT}: po nedoručení se řemeslník radši dozví víc než nic.
     */
    public function skippedAs(AssistantTurn $turn): ?string
    {
        $step = array_values(array_filter($this->journal->steps($turn)->toolResults(), fn ($step) => $step->tool_name === self::NAME && ! $step->is_error))[0] ?? null;
        if ($step === null) {
            return null;
        }
        try {
            // Obnova záznamu až tady: jeho graf vede ke katalogu nástrojů jako u zdrojů tahu.
            $call = app(TurnRestore::class)->callUnder($turn, TurnKey::call($turn->id, (int) $step->reply_seq, (int) $step->tool_index), self::NAME);
        } catch (InvalidArgumentException|ModelNotFoundException|UnsupportedFormatVersion) {
            return self::ALREADY_SENT;
        }

        return $call === null ? self::ALREADY_SENT : self::reason($call);
    }

    /** Důvod z volání; volání bez něj (tah z doby před #1993) je přání řemeslníka. */
    private static function reason(ToolCall $call): string
    {
        return ($call->input['reason'] ?? null) === self::ALREADY_SENT ? self::ALREADY_SENT : self::DECLINED;
    }

    /** Použila Bára v tahu `$turn` nástroj a prošel? Pak je tah vyřízený bez zprávy zákazníkovi. */
    public function skipped(AssistantTurn $turn): bool
    {
        return $this->journal->steps($turn)->succeeded(self::NAME);
    }
}
