<?php

namespace App\Domain\Proposals\Commands\EndRule;

use App\Domain\Actions\Actions;
use App\Domain\Actions\Actor;
use App\Domain\Actions\PayloadFields;
use App\Domain\Actions\Rejection;
use App\Domain\Actions\Result;
use App\Domain\Company\Persona\AssistantPersonas;
use App\Domain\Proposals\Commands\ApprovedCommand;
use App\Domain\Proposals\Commands\ComposesText;
use App\Domain\Proposals\Subjects\SubjectRef;
use App\Domain\Rules\Actions\EndRule;
use App\Domain\Rules\Book\RuleBook;
use App\Domain\Rules\Book\RuleBookEntry;
use App\Domain\Rules\Kinds\EndsInOwnWords;
use App\Domain\Rules\Kinds\RuleKinds;
use App\Support\Tenancy\CompanyContext;
use Illuminate\Support\Arr;

/**
 * Řemeslník potvrdil, že se Bára dohodou už řídit nemá (#1616, zakladatel 25. 11. 2026: „Přes Báru (Doporučeno)“,
 * u karty „Vždy s potvrzením“): po „ano“ dohodu ukončí {@see EndRule} za řemeslníka, který souhlasil. Návrh zakládá
 * nástroj parťáka `end_rule`; parťák sám dohodu neukončí nikdy (třída rizika „vždy na potvrzení“, `tradesman_only`).
 *
 * Vstup je ID platné verze (`rule_version_id`), tedy i očekávaná verze: dohodu, která mezitím skončila nebo ji
 * nahradila jiná, návrh nezaloží a schválená karta neprojde (`rule_version_not_current`), nic se nezapíše. Text karty skládá
 * ze vstupu ({@see ComposesText}) z platných dohod firmy ({@see RuleBook}, stejné řádky jako Šuplík): věta dohody
 * a pro koho platí, takže karta nemůže říkat jinou dohodu, než jaká skončí, a co bude platit potom: dohoda, která ji
 * převezme, výchozí stav druhu, nebo že se Bára zeptá ({@see RuleBook::after()}). Dohoda je firmy, ne subjektu návrhu.
 */
final readonly class EndRuleCommand implements ComposesText
{
    public const string NAME = 'end_rule';

    /** Kód odmítnutí, když taková platná dohoda ve firmě není (skončila, je nahrazená, nebo je to cizí ID). */
    public const string NOT_IN_FORCE = 'rule_not_in_force';

    /** Karta: věta dohody, kterou Bára přestane dodržovat, a pro koho platila; za ní, co bude platit potom. */
    private const string CARD = 'Přestanu se řídit: „%s“ Platí pro: %s.%s';

    /** Potom platí dohody nebo výchozí stav druhu (věty v uvozovkách za sebou). */
    private const string THEN = ' Pak platí: %s';

    /** Potom se Bára zeptá. */
    private const string ASKS = ' Pak se zeptám.';

    /** Potom platí dohody a ve zbytku se Bára zeptá. */
    private const string OTHERWISE_ASKS = ' Jinak se zeptám.';

    /** Dohoda pro roli nebo skupinu, když člen může mít jinou téhož druhu pro svou roli nebo skupinu (rozhodl orchestrátor). */
    private const string MEMBERS = ' Kdo má jinou dohodu pro svou roli nebo skupinu, u toho platí ta.';

    public function __construct(private Actions $actions, private RuleBook $rules, private RuleKinds $kinds, private AssistantPersonas $personas) {}

    public function name(): string
    {
        return self::NAME;
    }

    public function text(array $input): ?string
    {
        try {
            $entry = $this->entry($input);
        } catch (Rejection) {
            return null;
        }

        $kind = $this->kinds->get($entry->rule->kind);
        $own = $kind instanceof EndsInOwnWords ? $kind->endText($entry->rule->params, $this->personas->of(CompanyContext::active())->tradesmanAddress) : null;

        return $own ?? sprintf(self::CARD, $entry->rule->sentence, $entry->scopeLabel, $this->after($entry));
    }

    /** Co bude platit potom ({@see RuleBook::after()}), za větu karty. */
    private function after(RuleBookEntry $entry): string
    {
        $after = $this->rules->after($entry->rule);
        $then = $after['sentences'] === [] ? '' : sprintf(self::THEN, implode(' ', array_map(fn (string $sentence) => "„{$sentence}“", $after['sentences'])));
        $asks = $then === '' ? self::ASKS : self::OTHERWISE_ASKS;

        return $then.($after['asks'] ? $asks : '').($after['members'] ? self::MEMBERS : '');
    }

    public function validate(array $input, SubjectRef $subject): void
    {
        PayloadFields::only($input, ['rule_version_id'], [], 'invalid_payload');
        $this->entry($input);
    }

    /**
     * Platná dohoda firmy, kterou vstup ukončuje; ve firmě z kontextu.
     *
     * @param  array<string, mixed>  $input
     *
     * @throws Rejection `invalid_payload`, {@see self::NOT_IN_FORCE}
     */
    public function entry(array $input): RuleBookEntry
    {
        $id = strtolower((string) PayloadFields::id($input, 'rule_version_id', 'invalid_payload'));

        return array_find($this->rules->entries(), fn (RuleBookEntry $entry): bool => $entry->rule->versionId === $id)
            ?? throw new Rejection(self::NOT_IN_FORCE, 'Taková platná dohoda ve firmě není: mezitím skončila, nebo ji nahradila jiná.');
    }

    public function requiresSignature(): bool
    {
        return false;
    }

    public function actor(ApprovedCommand $command): Actor
    {
        return Actor::tradesman($command->companyId, $command->approvedBy);
    }

    public function execute(Actor $actor, ApprovedCommand $command): Result
    {
        return $this->actions->run($actor, new EndRule(Arr::string($command->input, 'rule_version_id')), $command->idempotencyKey);
    }
}
