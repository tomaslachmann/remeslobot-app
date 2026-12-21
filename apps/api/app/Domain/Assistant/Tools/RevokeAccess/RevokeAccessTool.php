<?php

namespace App\Domain\Assistant\Tools\RevokeAccess;

use App\Domain\AccessGrants\AccessGrants;
use App\Domain\AccessGrants\Actions\OfferAccess;
use App\Domain\AccessGrants\Actions\RevokeAccess;
use App\Domain\AccessGrants\Kinds\AccessKind;
use App\Domain\AccessGrants\Kinds\AccessKinds;
use App\Domain\AccessGrants\Kinds\ForgetsData;
use App\Domain\Actions\Actions;
use App\Domain\Actions\InvocationKeys;
use App\Domain\Ai\Schemas\StrictSchema;
use App\Domain\Ai\Tool;
use App\Domain\Ai\ToolCall;
use App\Domain\Assistant\AssistantMode;
use App\Domain\Assistant\AssistantTurn;
use App\Domain\Assistant\Modes\Tradesman\ConversationOwner;
use App\Domain\Assistant\StepLog\DirectWrites\RevokeAccess\RevokeAccessStep;
use App\Domain\Assistant\Tools\HisWords\HisWordsInTurn;
use App\Domain\Assistant\Tools\ToolOutcome;
use App\Domain\Assistant\Tools\ToolRun;
use App\Domain\Assistant\Tools\TurnTool;
use App\Support\Tenancy\CompanyContext;
use Illuminate\Support\Facades\Lang;

/**
 * Vypnutí přístupu na výslovný pokyn řemeslníka `revoke_access(said, access)` (#1634, story #82 UC-4, „kalendář ti už
 * nedám“; zakladatel 20. 12. 2026: „Bára sama (Doporučeno)“). Bára přístup vypne hned stejnou akcí jako vypínač v Účtu
 * ({@see RevokeAccess}, volná za uživatele jako `cancel_mistaken_appointment`), v deníku zůstane krok
 * {@see RevokeAccessStep} a Bára dostane, co je vypnuto a jestli se něco smazalo (říká modul druhu), jako fakt. Že to řemeslník v téhle zprávě řekl, doloží jeho
 * slova ({@see HisWordsInTurn}); který přístup myslí, pozná model, kód ověří druh. Přístup telefonu vypne jen jeho
 * držitel, přístup firmy kterýkoli člen; přístup, který Bára nemá, se nevypíná a Bára dostane větu. Klíč příkazu je ze
 * zprávy a druhu, takže totéž řečené jednou se vypne jednou. Jen režim řemeslník: zákazník, hovor ani porada nástroj
 * nemají (vypíná se jen na vyslovené přání v rozhovoru).
 */
final readonly class RevokeAccessTool implements TurnTool
{
    public const string NAME = 'revoke_access';

    /** TODO(#746): změna textu pro model bez evalu. */
    public const string NOT_GRANTED = 'Tenhle přístup nemáš, není co vypínat; nic se nezměnilo.';

    /**
     * Fakt pro Báru, ne věta pro uživatele. První `%s` je „ke kalendáři“ apod., druhé co se smazalo (`forgotten`
     * v `lang/cs/access_grants.php`), jen u druhu, který po odebrání data maže ({@see ForgetsData}). Znovu nabídnout ho Bára nejde do konce klidu ({@see OfferAccess::SNOOZED}),
     * ale řemeslník může vypínač v Účtu použít kdykoli, i během klidu, u druhů, které telefon umí povolit na kartě.
     * TODO(#746): změna textu pro model bez evalu.
     */
    public const string REVOKED = 'Přístup %s je vypnutý%s. Pracuješ dál bez něj.';

    private const string ENABLE_IN_ACCOUNT = 'Řemeslník ho může znovu zapnout v Účtu v oddílu Přístupy, pokud to jeho verze aplikace podporuje a telefon dá oprávnění. Větou to nejde a sama ho teď nabídnout nemůžeš.';

    private const string UNAVAILABLE = 'Znovu zapnout ho teď nejde odnikud, ani v aplikaci, ani větou, a sama ho nabídnout nemůžeš.';

    /** TODO(#746): změna textu pro model bez evalu. */
    private const string FAILED = 'Přístup se nevypnul: ';

    /** TODO(#746): změna textu pro model bez evalu; TODO(#1638): případ v eval sadě. */
    private const string DESCRIPTION = 'Vypne ti přístup (access), když ti ho řemeslník v téhle zprávě výslovně bere, třeba „kalendář ti už nedám“. '
        .'Vypne se hned a smaže se i to, co jsi z přístupu získala. Když z jeho slov není jasné, který přístup myslí, zeptej se a nehádej.';

    private const string SAID_DESCRIPTION = 'Jeho věta nebo část věty, ve které ti přístup bere, doslova z jeho zprávy, jak ji napsal. Nic nepřidávej.';

    public function __construct(private Actions $actions, private AccessKinds $kinds, private HisWordsInTurn $words) {}

    public function name(): string
    {
        return self::NAME;
    }

    public function definition(): Tool
    {
        return new Tool(self::NAME, self::DESCRIPTION, json_encode(StrictSchema::object([
            'said' => ['type' => 'string', 'description' => self::SAID_DESCRIPTION],
            'access' => ['type' => 'string', 'enum' => array_map(fn (AccessKind $kind): string => $kind->name(), $this->kinds->all()), 'description' => 'Který přístup vypnout.'],
        ]), StrictSchema::JSON_FLAGS));
    }

    /** Třída rizika je typ akce (ADR 0041): volná za uživatele, zákazníkovi nikdy. */
    public function riskType(): string
    {
        return RevokeAccess::class;
    }

    public function person(ToolCall $call, AssistantTurn $turn): ?string
    {
        return null;
    }

    public function defer(ToolCall $call, ToolRun $run): null
    {
        return null;
    }

    public function modes(): array
    {
        return [AssistantMode::Tradesman];
    }

    public function run(ToolCall $call, ToolRun $run): ToolOutcome
    {
        $said = $call->input['said'] ?? null;
        if (! is_string($said) || $this->words->messages($run, trim($said)) === null) {
            return ToolOutcome::error(HisWordsInTurn::NOT_HIS_WORDS);
        }
        $access = $call->input['access'] ?? null;
        $kind = is_string($access) ? $this->kinds->find($access) : null;
        if ($kind === null) {
            return ToolOutcome::error(self::FAILED.'takový přístup neznám.');
        }
        $key = InvocationKeys::fromMessage(self::NAME, $run->turn->lastInput(), $kind->name());
        $done = $this->actions->completed($run->actor(), RevokeAccess::class, $key);
        if ($done === null) {
            // Vypnout jde jen přístup, který Bára má (u přístupu telefonu u toho, s kým mluví; review #2152 L1).
            $holder = $kind->holder(ConversationOwner::of($run->turn));
            if (CompanyContext::run($run->turn->companyId, fn (): string => AccessGrants::state($kind->name(), $holder)['state']) !== AccessGrants::GRANTED) {
                return new ToolOutcome(self::NOT_GRANTED);
            }
        }
        $result = $done ?? $this->actions->run($run->actor(), new RevokeAccess($kind->name()), $key);

        if (! $result->ok()) {
            return ToolOutcome::fromAction($result, self::FAILED.(string) $result->reason);
        }

        $fact = sprintf(self::REVOKED, Lang::get("access_grants.kinds.{$kind->name()}.to"), $kind instanceof ForgetsData ? Lang::get("access_grants.kinds.{$kind->name()}.forgotten") : '');
        // TODO(#1636): Účet má vlastní seznam druhů (mobil `accessKinds`); dnes se shoduje s `grantsOnCard`, shodu hlídá `stepSubjects.test.ts`.
        $next = $this->kinds->grantsOnCard($kind->name()) ? self::ENABLE_IN_ACCOUNT : self::UNAVAILABLE;

        return ToolOutcome::fromAction($result, $fact.' '.$next);
    }
}
