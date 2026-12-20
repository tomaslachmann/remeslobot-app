<?php

namespace App\Domain\Assistant\Tools\OfferAccess;

use App\Domain\AccessGrants\Actions\OfferAccess;
use App\Domain\AccessGrants\Kinds\AccessKind;
use App\Domain\AccessGrants\Kinds\AccessKinds;
use App\Domain\AccessGrants\Kinds\GrantsOnCard;
use App\Domain\AccessGrants\Kinds\NotUsedYet;
use App\Domain\Actions\Actions;
use App\Domain\Ai\Schemas\StrictSchema;
use App\Domain\Ai\Tool;
use App\Domain\Ai\ToolCall;
use App\Domain\Assistant\AssistantMode;
use App\Domain\Assistant\AssistantTurn;
use App\Domain\Assistant\Modes\Tradesman\ConversationOwner;
use App\Domain\Assistant\Subjects\TurnSubjects;
use App\Domain\Assistant\Tools\Deferral;
use App\Domain\Assistant\Tools\TextQuestion\TextQuestion;
use App\Domain\Assistant\Tools\ToolOutcome;
use App\Domain\Assistant\Tools\ToolRun;
use App\Domain\Assistant\Tools\TurnTool;
use App\Domain\Proposals\Actions\RaiseProposal;
use App\Domain\Proposals\Proposals;
use App\Domain\Proposals\Subjects\Conversation\ConversationSubject;
use App\Domain\Proposals\Subjects\SubjectRef;
use App\Domain\Proposals\TurnKey;
use App\Domain\Proposals\Types\Question\Contents\AccessOffer\AccessOfferContent;
use App\Domain\Proposals\Types\Question\QuestionType;

/**
 * Nabídka přístupu `offer_access(access, text)` (#1634, story #82 UC-3): Bára nabídne řemeslníkovi, se kterým mluví, přístup
 * (kalendář, kontakty…) ve chvíli, kdy jí pomůže; kdy, rozhoduje ona, ne pravidlo (#77, zakladatel 3. 11. 2026). Zapíše
 * nabídku akcí {@see OfferAccess} a položí kartu „Povolit / Teď ne“ ({@see AccessOfferContent}; „Povolit“ jen u druhu, který telefon z karty povolí, {@see GrantsOnCard}) s její větou a s tím, co
 * s přístupem uvidí. Udělený přístup ani přístup do 14 dní po „Teď ne“ nebo po vypnutí kartu nedá, Bára dostane větu proč.
 * Udělit přístup nemůže nikdo jiný než telefon uživatele. Karta je vždy v rozhovoru člena, kterému přístup patří (povolit ho
 * může jen jeho telefon). V rozhovoru s řemeslníkem a v myšlení (porada je pořád Bára, zakladatel 11. 12. 2026; nabídka
 * vzniká ze složky, UC-3); zákazník ani hovor nástroj nemají.
 */
final readonly class OfferAccessTool implements TurnTool
{
    public const string NAME = 'offer_access';

    /**
     * Fakt o tom, co se stalo: nabídka vznikla a čeká (živá zkouška 20. 12. 2026: „přístup nemáš“ na začátku Bára četla
     * jako nabídku, která nevznikla, a „teď ne“ pak nezapsala). Povolit jde jen ťuknutím v telefonu (#1635).
     * TODO(#746): změna textu pro model bez evalu.
     */
    public const string OFFERED = 'Nabídka je u řemeslníka a čeká na jeho odpověď. Odmítnout ji může už teď, povolit jen v telefonu, větou ne. Přístup zatím nemáš.';

    /** Druh bez „Povolit“ (oznámení, přesměrování hovorů). TODO(#746): změna textu pro model bez evalu. */
    public const string OFFERED_NOT_ALLOWABLE = 'Nabídka je u řemeslníka a čeká na jeho odpověď. Odmítnout ji může už teď, povolit zatím ne: to aplikace ještě neumí. Přístup proto nemáš.';

    /** TODO(#746): změna textu pro model bez evalu. */
    public const string GRANTED = 'Tenhle přístup už máš, nenabízej ho.';

    /** TODO(#746): změna textu pro model bez evalu. */
    public const string SNOOZED = 'Řemeslník tenhle přístup před méně než 14 dny odmítl nebo vypnul. Teď ho nenabízej a pracuj bez něj.';

    /** TODO(#746): změna textu pro model bez evalu. */
    public const string PENDING = 'Nabídka tohohle přístupu už u řemeslníka čeká, znovu ji nepokládej.';

    /** TODO(#746): změna textu pro model bez evalu. */
    public const string NO_MEMBER = 'Nevím, komu přístup nabízíš: pošli user_id z části missing_access ve složce (v rozhovoru s řemeslníkem null). Nic se nenabídlo.';

    private const string FAILED = 'Nabídku nešlo položit';

    /** TODO(#746): změna textu pro model bez evalu; TODO(#1638): případ v eval sadě. */
    private const string DESCRIPTION = 'Nabídne řemeslníkovi přístup k jeho telefonu nebo firmě (access), když ti v téhle chvíli opravdu pomůže, třeba kalendář, když domlouváš termín. '
        .'text je jedna věta, co z toho bude mít on. Co s přístupem uvidíš a co ne, přidá karta sama, nepiš to. '
        .'Na nabídku ti může odpovědět i tady: „teď ne“ zapíšeš na její kartu. Povolit ho jde jen ťuknutím v telefonu, větou ne: '
        .'když řekne, že ho povoluje, na kartu nic nezapisuj, přístup nemáš, dokud ho v telefonu nepovolí, a řekni mu to po pravdě. '
        .'Oznámení a přesměrování hovorů povolit zatím nejde ani v telefonu, aplikace to ještě neumí. Když výsledek řekne, že ho máš nebo ho odmítl, nenabízej ho.';

    public function __construct(private AccessKinds $kinds, private Actions $actions, private Proposals $proposals) {}

    public function name(): string
    {
        return self::NAME;
    }

    public function definition(): Tool
    {
        return new Tool(self::NAME, self::DESCRIPTION, json_encode(StrictSchema::object([
            'access' => ['type' => 'string', 'enum' => array_map(fn (AccessKind $kind): string => $kind->name(), $this->kinds->all()), 'description' => 'Který přístup nabízíš.'],
            'text' => ['type' => 'string', 'description' => 'Jedna věta, co z přístupu řemeslník bude mít.'],
            'user_id' => ['type' => ['string', 'null'], 'description' => 'Komu přístup nabízíš: user_id z části missing_access ve složce. V rozhovoru s řemeslníkem null, nabízíš jemu.'],
        ]), StrictSchema::JSON_FLAGS));
    }

    public function riskType(): string
    {
        return RaiseProposal::class;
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
        return [AssistantMode::Tradesman, AssistantMode::Watcher];
    }

    public function run(ToolCall $call, ToolRun $run): ToolOutcome
    {
        $access = is_string($call->input['access'] ?? null) ? $call->input['access'] : '';
        $text = is_string($call->input['text'] ?? null) ? trim($call->input['text']) : '';
        if ($text === '' || mb_strlen($text) > TextQuestion::MAX_QUESTION_LENGTH) {
            return ToolOutcome::error('Pošli text: jednu krátkou větu, co z přístupu řemeslník bude mít. Nic se nenabídlo.');
        }
        $userId = $this->member($call, $run);
        if ($userId === null) {
            return ToolOutcome::error(self::NO_MEMBER);
        }
        $offered = $this->actions->run($run->actor(), new OfferAccess($access, $userId), $run->idempotencyKey);
        $refusal = $offered->ok() ? null : match ($offered->rejectionCode('')) {
            OfferAccess::ALREADY_GRANTED => self::granted($this->kinds->get($access)),
            OfferAccess::SNOOZED => self::SNOOZED,
            default => "Nic se nenabídlo: {$offered->reason}",
        };
        if ($refusal !== null) {
            return ToolOutcome::fromAction($offered, $refusal);
        }

        // Táž nabídka u člena čeká nejvýš jednou i při souběhu porady a rozhovoru: klíč skupiny drží unikátní index (#226).
        $conversation = new SubjectRef(ConversationSubject::NAME, $userId);
        $groupKey = RaiseProposal::groupKey(QuestionType::NAME, $conversation, AccessOfferContent::NAME.':'.$access);
        $content = AccessOfferContent::content($access, $text);
        $raised = $this->proposals->raise($run->actor(), $run->proposal($call, QuestionType::NAME, $conversation, $content, TurnKey::question($run->idempotencyKey), $groupKey));
        if ($raised->rejectionCode('') === RaiseProposal::ALREADY_PENDING) {
            return ToolOutcome::fromAction($raised, self::PENDING);
        }

        return ToolOutcome::ofProposal($raised, $this->kinds->grantsOnCard($access) ? self::OFFERED : self::OFFERED_NOT_ALLOWABLE, self::FAILED);
    }

    /** Udělený přístup: nenabízet; je-li z něj zatím jen povolení ({@see NotUsedYet}), pravdivě i to. */
    private static function granted(AccessKind $kind): string
    {
        return self::GRANTED.($kind instanceof NotUsedYet ? ' '.mb_ucfirst($kind->note()).'.' : '');
    }

    /**
     * Komu se přístup nabízí: v rozhovoru řemeslník, se kterým Bára mluví (jiného člena nabídka nezmění), jinde (porada,
     * myšlení nad poptávkou) člen z `user_id` ze složky. Že je aktivním členem firmy, ověří akce {@see OfferAccess}.
     */
    private function member(ToolCall $call, ToolRun $run): ?string
    {
        $subject = app(TurnSubjects::class)->proposalSubjectOf($run->turn);
        $given = is_string($call->input['user_id'] ?? null) && $call->input['user_id'] !== '' ? strtolower($call->input['user_id']) : null;
        if ($subject->type !== ConversationSubject::NAME) {
            return $given;
        }
        $owner = ConversationOwner::of($run->turn);

        return $given === null || $given === $owner ? $owner : null;
    }
}
