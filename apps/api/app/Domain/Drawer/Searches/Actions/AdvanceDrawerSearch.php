<?php

namespace App\Domain\Drawer\Searches\Actions;

use App\Domain\Actions\Action;
use App\Domain\Actions\ActionContext;
use App\Domain\Actions\ForgettableInput;
use App\Domain\Actions\LockedAggregate;
use App\Domain\Actions\Rejection;
use App\Domain\Actions\Risk\CustomerNever\CustomerNever;
use App\Domain\Actions\Risk\Free\Free;
use App\Domain\Company\Persona\AssistantPersona;
use App\Domain\Company\Persona\AssistantPersonas;
use App\Domain\Drawer\Records\RecordRow;
use App\Domain\Drawer\Searches\DrawerSearch;
use App\Domain\Drawer\Searches\DrawerSearchState;

/**
 * Posune hledání v šuplíku (#896): za běhu zapíše, kde Bára zrovna hledá ({@see status()}), na
 * konci její větu a záznamy, ze kterých ji má ({@see answered()}, #845), nebo že to nedohledala
 * ({@see failed()}). Jiný zápis složit
 * nejde. Hledání, které už skončilo nebo ho řemeslník zrušil, nechá být a vrátí, jak na tom je:
 * opakovaný nebo pozdní zápis nepřepíše odpověď, kterou řemeslník vidí, ani zrušené hledání.
 *
 * Zapisuje jen Bára za toho, kdo se ptal (`Actor::assistantFor` vlastníka hledání), v jeho
 * `UserContext` (RLS `company_user_owner`); bez něj hledání nenajde.
 *
 * Věta, text stavu i řádky záznamů můžou jmenovat lidi a jako vstup příkazu jsou i v
 * `action_invocations.input`, bez vazby na člověka (ADR 0040).
 * Výmaz člověka smaže hledání celé firmy i s odpověďmi a vyprázdní vstupy téhle akce (krok
 * `assistant_derived_texts`, #298, #1570). Odpověď, která přijde až po smazání hledání, hledání nenajde a její
 * záznam příkazu zmizí s transakcí `UserContext`, ve které akce běží.
 *
 * Třída rizika: zápis bez dopadu ven (`Free`); strana zákazníka do šuplíku řemeslníka nesahá
 * nikdy (`CustomerNever`).
 */
final readonly class AdvanceDrawerSearch implements Action, CustomerNever, ForgettableInput, Free
{
    /** Věta, když to Bára nedohledala (rozhodnutí manažera k #896: jedna pro všechny důvody), v jejím rodě. */
    private const array NOT_FOUND = ['Teď jsem to nedohledala,', 'Teď jsem to nedohledal,'];

    /** Její druhá půlka v oslovení řemeslníka. */
    private const array TRY_AGAIN = [' zkus to říct jinak.', ' zkuste to říct jinak.'];

    private function __construct(
        public string $searchId,
        /** Tah, který hledání posouvá; `null`, když ho dorovnává čtení ({@see DrawerSearch::caughtUp()}). */
        public ?string $turnId,
        public DrawerSearchState $state,
        /** Text stavu, nebo věta odpovědi; větu, že to nedohledala, skládá akce sama. */
        public ?string $text,
        /**
         * Řádky záznamů pod větou ({@see RecordRow::toArray()}), jak je při podání přečetl registr.
         *
         * @var list<array<string, mixed>>
         */
        public array $records = [],
    ) {}

    /** Bára napsala, kde zrovna hledá. */
    public static function status(string $searchId, string $turnId, string $text): self
    {
        return new self($searchId, $turnId, DrawerSearchState::Searching, $text);
    }

    /**
     * Bára odpověděla větou; `$records` jsou záznamy, ze kterých ji má, a jdou pod ni.
     *
     * @param  list<array<string, mixed>>  $records
     */
    public static function answered(string $searchId, string $turnId, string $sentence, array $records = []): self
    {
        return new self($searchId, $turnId, DrawerSearchState::Done, $sentence, $records);
    }

    /** Bára to nedohledala: řemeslník dostane větu, ať to zkusí říct jinak. */
    public static function failed(string $searchId, ?string $turnId): self
    {
        return new self($searchId, $turnId, DrawerSearchState::Failed, null);
    }

    /** Věta, kterou řemeslník dostane, když to Bára nedohledala. */
    public static function fallbackSentence(AssistantPersona $persona): string
    {
        return $persona->gender->pick(...self::NOT_FOUND).$persona->tradesmanAddress->pick(...self::TRY_AGAIN);
    }

    /** @throws Rejection */
    public function handle(ActionContext $context): array
    {
        $search = LockedAggregate::find(DrawerSearch::class, $this->searchId);

        if (! $context->actor->assistsUser() || $context->actor->id !== strtolower($search->user_id)) {
            throw new Rejection('not_search_owner', 'V hledání můžu pokračovat jen za toho, kdo se ptal.');
        }
        if ($search->state !== DrawerSearchState::Searching) {
            return ['state' => $search->state->value];
        }
        $search->turn_id = $this->turnId ?? $search->turn_id;

        if ($this->state === DrawerSearchState::Searching) {
            $search->status_text = $this->text;
        } else {
            $search->state = $this->state;
            $search->answer = ['sentence' => $this->text ?? self::fallbackSentence(app(AssistantPersonas::class)->of($context->companyId())), 'records' => $this->records];
        }
        $search->save();

        return ['state' => $search->state->value];
    }
}
