<?php

namespace App\Domain\Assistant\Tools\CloseHandoff;

use App\Domain\Actions\Actions;
use App\Domain\Actions\Result;
use App\Domain\Ai\Tool;
use App\Domain\Ai\ToolCall;
use App\Domain\Assistant\AssistantMode;
use App\Domain\Assistant\AssistantTurn;
use App\Domain\Assistant\FollowUp\CustomerFollowUp;
use App\Domain\Assistant\Modes\TurnModes;
use App\Domain\Assistant\Subjects\TurnInput;
use App\Domain\Assistant\Subjects\TurnSubjects;
use App\Domain\Assistant\Tools\Deferral;
use App\Domain\Assistant\Tools\ToolOutcome;
use App\Domain\Assistant\Tools\ToolRun;
use App\Domain\Assistant\Tools\TurnTool;
use App\Domain\Proposals\Actions\AnswerInConversation;
use App\Domain\Proposals\Proposal;
use App\Domain\Proposals\Proposals;
use App\Support\Tenancy\CompanyContext;
use App\Support\Tenancy\UserContext;
use Illuminate\Support\Str;
use IntlChar;

/**
 * Předání, které Bára zavře sama podle odpovědi řemeslníka v rozhovoru (#616, zakladatel 7. 11. 2026:
 * „Bára ji zavře sama (Recommended)“; 8. 11. 2026: „Jen předání (Recommended)“): `close_handoff(proposal_id, said)`.
 * Že je to odpověď a jestli se to má zákazník dozvědět (`tell_customer`), posoudí model (ADR 0041). Kód hlídá jen to, co je jeho: že věc patří firmě a čeká,
 * že ji jde v rozhovoru zavřít ({@see AnswerInConversation}) a že `said` jsou doslova řemeslníkova slova
 * z tohoto tahu, takže se do odpovědi nedostane to, co řekl někdo jiný (třeba zákazník v obsahu).
 *
 * Sám nástroj zákazníkovi nic neposílá: po zavření na to naváže samostatný tah ({@see CustomerFollowUp}, #731;
 * zakladatel 8. 11. 2026: „Bára mu odpoví (Recommended)“), když k zákazníkovi vůbec jde. Výsledek Báře řekne
 * po pravdě, co bude dál, ať to neřekne řemeslníkovi jinak.
 * Jen režim řemeslníka: řemeslník a zákazník nesdílejí nástroje (`ToolModeSidesTest`).
 */
final readonly class CloseHandoffTool implements TurnTool
{
    public const string NAME = 'close_handoff';

    private const string DESCRIPTION = 'Zavolej, když ti řemeslník tady v rozhovoru odpověděl na věc od zákazníka, která na něj čekala (mezi open_proposals s kind handoff, je u ní, co zákazník chtěl). '
        .'Věc se tím u něj vyřídí a zákazníkovi to pak samostatně napíšeš, pokud v tell_customer neřekneš, že ne; výsledek ti řekne, co bude dál. '
        .'Posuď, jestli je to opravdu odpověď na tuhle věc: když se jen ptá, přemýšlí nahlas nebo mluví o něčem jiném, nevolej to. '
        .'Jiné věci než handoff si vyřizuje sám, ty tímhle nástrojem zavřít nejde.';

    private const string PROPOSAL_DESCRIPTION = 'ID té věci z open_proposals.';

    private const string SAID_DESCRIPTION = 'Jeho slova k téhle věci, doslova z jeho zprávy, jak je napsal, nic nepřidávej. Když ve zprávě řeší víc věcí, vezmi jen to, co se týká téhle.';

    private const string TELL_DESCRIPTION = 'Má se to zákazník dozvědět? true: napíšeš mu to samostatně podle jeho slov. false: když z jeho slov plyne, že zákazníkovi nic poslat nechce; věc se jen zavře a zákazník nic nedostane.';

    public const string SETTLED = 'Vyřízeno, tahle věc na řemeslníka už nečeká.';

    /** Zákazník se to dozví v samostatném tahu; přes kartu jde jen sleva (#830). */
    public const string CLOSED = self::SETTLED.' Zákazník: %s. Zákazníkovi napíšeš podle slov řemeslníka hned po tomhle sama, teď pro to nic dalšího nevolej a žádnou zprávu nepřipravuj. Řekni řemeslníkovi po pravdě, že to předáš, a komu, ať pozná případnou záměnu, a když v tom je sleva, že řemeslníkovi přijde karta ke schválení.';

    /** Řemeslník vzkaz nechce (zakladatel 8. 11. 2026: „Respektovat (Recommended)“). */
    public const string KEPT = self::SETTLED.' Zákazník: %s. Zákazníkovi nic nenapíšeš, řemeslník to tak chce. Řekni mu, koho se to týkalo, ať pozná případnou záměnu.';

    /** Zákazník, o kterém jméno nevíme; Bára ho neskloňuje, stojí samostatně za dvojtečkou. */
    private const string UNNAMED = 'jméno neznám';

    public const string NOT_WAITING = 'Tahle věc už na něj nečeká, znovu ji neřeš.';

    /** Tah zákazníka věc mezitím nahradil upřesněnou otázkou (#221): odpověď k ní nedošla. */
    public const string REPLACED = 'Zákazník to mezitím upřesnil a věc teď čeká jako nová otázka na kartě; tahle odpověď k ní nedošla a zákazník nic nedostane. Řekni mu to po pravdě a ať odpoví na kartě, kde vidí, co zákazník doplnil.';

    public const string NOT_CLOSABLE = 'Tohle se takhle nevyřizuje, o tom rozhodne on sám.';

    /** Nejkratší slova, která jde brát jako odpověď: jeden znak se v jeho zprávě najde skoro vždycky. */
    private const int MIN_SAID_LENGTH = 2;

    public const string NOT_HIS_WORDS = 'Tohle v jeho zprávě doslova není. Pošli přesně jeho slova k téhle věci; když k tomu nic neřekl, nevolej to.';

    public function __construct(
        private Actions $actions,
        private Proposals $proposals,
        private TurnSubjects $subjects,
        private TurnModes $modes,
        private CustomerFollowUp $followUps,
    ) {}

    public function name(): string
    {
        return self::NAME;
    }

    public function definition(): Tool
    {
        return new Tool(self::NAME, self::DESCRIPTION, json_encode([
            'type' => 'object',
            'properties' => [
                'proposal_id' => ['type' => 'string', 'description' => self::PROPOSAL_DESCRIPTION],
                'said' => ['type' => 'string', 'minLength' => self::MIN_SAID_LENGTH, 'description' => self::SAID_DESCRIPTION],
                'tell_customer' => ['type' => 'boolean', 'description' => self::TELL_DESCRIPTION],
            ],
            'required' => ['proposal_id', 'said', 'tell_customer'],
        ], JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE));
    }

    /** Třída rizika je typ akce (ADR 0041): řemeslník to řekl sám, potvrzení nepotřebuje. */
    public function riskType(): string
    {
        return AnswerInConversation::class;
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
        return [AssistantMode::Tradesman];
    }

    public function run(ToolCall $call, ToolRun $run): ToolOutcome
    {
        $id = $call->input['proposal_id'] ?? null;
        $said = $call->input['said'] ?? null;
        $tell = ($call->input['tell_customer'] ?? null) === true;

        // Obnova tahu kontroly stavu přeskočí: akce pod tímto klíčem už proběhla.
        $done = $this->actions->completed($run->actor(), AnswerInConversation::class, $run->idempotencyKey);
        if ($done !== null && is_string($id)) {
            return ToolOutcome::fromAction($done, $this->closed($run, strtolower($id), $tell, $this->resumedObstacle($run, strtolower($id), $tell, $done)));
        }

        if (! is_string($id) || ! is_string($said) || ! $this->waiting($run, strtolower($id))) {
            return ToolOutcome::error(is_string($id) ? $this->notWaiting($run, strtolower($id)) : self::NOT_WAITING);
        }
        $message = $this->hisMessages($run, trim($said));
        if ($message === null) {
            return ToolOutcome::error(self::NOT_HIS_WORDS);
        }

        // Slib se dává podle stavu před zavřením: známá překážka žádnou událost nezapíše, Bára ji řekne hned.
        $obstacle = $this->obstacle($run, strtolower($id));

        return $this->outcome($run, strtolower($id), $tell, $obstacle, $this->actions->run($run->actor(), new AnswerInConversation(strtolower($id), trim($said), $tell && $obstacle === null, $message), $run->idempotencyKey));
    }

    private function outcome(ToolRun $run, string $id, bool $tell, ?string $obstacle, Result $result): ToolOutcome
    {
        if ($result->ok()) {
            return ToolOutcome::fromAction($result, $this->closed($run, $id, $tell, $obstacle));
        }

        return ToolOutcome::fromAction($result, $result->rejectionCode('') === 'not_closable_in_conversation' ? self::NOT_CLOSABLE : $this->notWaiting($run, $id));
    }

    /** Proč věc nečeká: nahradil ji tah zákazníka (odpověď patří na kartu nástupce), nebo je vyřízená. */
    private function notWaiting(ToolRun $run, string $id): string
    {
        $owner = $run->actor()->id ?? '';
        $replaced = Str::isUuid($id) && CompanyContext::run($run->turn->companyId, fn (): bool => UserContext::run($owner, fn (): bool => $this->proposals->openReplacement($id) !== null));

        return $replaced ? self::REPLACED : self::NOT_WAITING;
    }

    /** Věta po zavření: komu to Bára předá. */
    public static function closedFor(?string $customer): string
    {
        return sprintf(self::CLOSED, $customer ?? self::UNNAMED);
    }

    /** Věta po zavření bez vzkazu: koho se to týkalo. */
    public static function keptFor(?string $customer): string
    {
        return sprintf(self::KEPT, $customer ?? self::UNNAMED);
    }

    /** Věta po zavření, když se to zákazník nedozví: koho se to týká, pokud o něm jméno víme, a proč. */
    public static function blockedFor(?string $customer, string $obstacle): string
    {
        return self::SETTLED.($customer === null ? '' : " Zákazník: {$customer}.").' '.$obstacle;
    }

    /** Obnova tahu řekne, co slíbilo zavření: slib platí i s překážkou, která vznikla až potom. */
    private function resumedObstacle(ToolRun $run, string $id, bool $tell, Result $done): ?string
    {
        if (($done->data[AnswerInConversation::RELAY_PROMISED] ?? false) === true) {
            return null;
        }

        return $this->obstacle($run, $id) ?? ($tell ? CustomerFollowUp::NOT_RELAYED : null);
    }

    private function obstacle(ToolRun $run, string $id): ?string
    {
        return CompanyContext::run($run->turn->companyId, fn (): ?string => $this->followUps->obstacle(Proposal::query()->findOrFail($id), AssistantMode::Customer));
    }

    /** Co po zavření Bára řemeslníkovi po pravdě řekne: předá to zákazníkovi, nechá to být, nebo proč to nejde. */
    private function closed(ToolRun $run, string $id, bool $tell, ?string $obstacle): string
    {
        return CompanyContext::run($run->turn->companyId, function () use ($id, $tell, $obstacle): string {
            $customer = $this->followUps->customerName(Proposal::query()->findOrFail($id));

            if ($obstacle !== null && ($tell || $obstacle === CustomerFollowUp::NOT_A_CUSTOMER)) {
                return self::blockedFor($customer, $obstacle);
            }

            return $tell ? self::closedFor($customer) : self::keptFor($customer);
        });
    }

    /** Čeká ta věc na uživatele tahu, vidí ji ve své firmě a nepatří do cizího rozhovoru? */
    private function waiting(ToolRun $run, string $id): bool
    {
        $owner = $run->actor()->id ?? '';

        return Str::isUuid($id) && CompanyContext::run($run->turn->companyId, fn (): bool => UserContext::run($owner, fn (): bool => $this->proposals->open()->whereKey($id)->exists()));
    }

    /**
     * Všechny jeho zprávy z tohoto tahu za sebou, ať kontrola vidí i výhradu z další zprávy; `null` = neřekl
     * to. `$said` musí být v některé z nich jako celá slova; mezery a zalomení řádků se neporovnávají doslova. Hlídá to jen, že jsou to jeho
     * slova, ne že patří k téhle věci: to posuzuje Bára (ADR 0041), proto i krátké „ne“ z jiné věty projde.
     */
    private function hisMessages(ToolRun $run, string $said): ?string
    {
        $words = Str::squish($said);
        if (mb_strlen($words) < self::MIN_SAID_LENGTH) {
            return null;
        }
        $turn = $run->turn;
        $inputs = CompanyContext::run($turn->companyId, fn () => $this->subjects->get($turn->subjectType)
            ->inputs($turn->subjectId, $this->modes->of($turn->mode)->sources(), $turn->afterInputId, $turn->lastInputId, resume: true));
        $bodies = array_map(fn (TurnInput $input): string => $input->body, array_filter($inputs->items, fn (TurnInput $input): bool => $input->from !== TurnInput::FROM_FAILED_DECISION));

        return array_any($bodies, fn (string $body): bool => self::containsWholeWords(Str::squish($body), $words)) ? implode("\n", $bodies) : null;
    }

    /**
     * Stačí jeden výskyt, který není kouskem jiného slova: dřívější uvnitř slova („nechci, ne“) nevadí.
     * Okraj se hlídá jen tam, kde jeho slova sama začínají nebo končí písmenem či číslicí: „Ne,“ v „Ne,díky“ kousek jiného slova není.
     * Poloha je v bajtech, UTF-8 se najde jen na začátku znaku.
     */
    private static function containsWholeWords(string $message, string $words): bool
    {
        $offset = 0;
        while (($at = strpos($message, $words, $offset)) !== false) {
            $before = mb_substr(substr($message, 0, $at), -1);
            $after = mb_substr(substr($message, $at + strlen($words)), 0, 1);
            $cutAtStart = self::continuesWord(mb_substr($words, 0, 1)) && self::continuesWord($before);
            $cutAtEnd = self::continuesWord(mb_substr($words, -1)) && self::continuesWord($after);
            if (! $cutAtStart && ! $cutAtEnd) {
                return true;
            }
            $offset = $at + 1;
        }

        return false;
    }

    /** Písmeno nebo číslice; patří sem i diakritika zapsaná samostatně za písmenem (rozložený Unicode). Prázdný řetězec je okraj zprávy. */
    private static function continuesWord(string $character): bool
    {
        return $character !== '' && (IntlChar::isalnum($character) === true || IntlChar::getCombiningClass($character) > 0);
    }
}
