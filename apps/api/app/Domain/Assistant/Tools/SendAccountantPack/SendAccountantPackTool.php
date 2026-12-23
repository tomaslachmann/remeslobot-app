<?php

namespace App\Domain\Assistant\Tools\SendAccountantPack;

use App\Domain\Actions\Actions;
use App\Domain\Actions\Rejection;
use App\Domain\Ai\Schemas\StrictSchema;
use App\Domain\Ai\Tool;
use App\Domain\Ai\ToolCall;
use App\Domain\Assistant\AssistantMode;
use App\Domain\Assistant\AssistantTurn;
use App\Domain\Assistant\Subjects\TurnSubjects;
use App\Domain\Assistant\Tools\CardAnswerHints\CardAnswerHints;
use App\Domain\Assistant\Tools\CardByAgreement\CardByAgreement;
use App\Domain\Assistant\Tools\CardInResult\CardInResult;
use App\Domain\Assistant\Tools\CommandCards\CommandCards;
use App\Domain\Assistant\Tools\Deferral;
use App\Domain\Assistant\Tools\PersonTargets;
use App\Domain\Assistant\Tools\ToolOutcome;
use App\Domain\Assistant\Tools\ToolRun;
use App\Domain\Assistant\Tools\TurnTool;
use App\Domain\Exports\Actions\SharePack;
use App\Domain\Exports\Actions\StartExport;
use App\Domain\Exports\CompanyExport;
use App\Domain\Exports\Kinds\AccountantPack\AccountantPack;
use App\Domain\Exports\Kinds\AccountantPack\PackGaps;
use App\Domain\Exports\Kinds\ExportKinds;
use App\Domain\Exports\Messages\PackClaim;
use App\Domain\People\Merge\PersonMerge;
use App\Domain\People\Person;
use App\Domain\People\Roles\PersonRole;
use App\Domain\Proposals\Actions\RaiseProposal;
use App\Domain\Proposals\Commands\SendAccountantPack\SendAccountantPackCommand;
use App\Domain\Proposals\Proposal;
use App\Domain\Proposals\Types\CommandCall;
use App\Support\Tenancy\CompanyContext;
use App\Support\Time\LocalDate;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Collection;
use InvalidArgumentException;

/**
 * „Pošli účetní podklady za říjen“ `send_accountant_pack(month, person_id?, rebuild?)` (#1626, UC-3 story #72): nad hotovým
 * balíkem měsíce založí kartu {@see SendAccountantPackCommand}. Jestli se Bára zeptá, nebo pošle sama, rozhoduje dohoda
 * ({@see CardByAgreement}, oblast podkladů pro účetní); bez dohody se zeptá. Balík, který ještě není, spustí a řekne, že se
 * připravuje: skládá ho fronta a hotový oznámí řemeslníkovi jako jiný export, poslat ho pak jde dalším voláním.
 *
 * Účetní je člověk s rolí účetní; je-li jich víc, vybere řemeslník. Balík, který už odešel, se znovu nepošle; na výslovné
 * přání (`rebuild`) se sestaví nový. Balík z doby před koncem měsíce, který už skončil, úplný není: místo něj se sestaví nový,
 * i když už odešel ({@see AccountantPack::outdated()}). Co v balíku chybí, nese výsledek jako fakt ({@see PackGaps}).
 * Jen v režimu řemeslník.
 */
final readonly class SendAccountantPackTool implements TurnTool
{
    public const string NAME = 'send_accountant_pack';

    /** Nová karta nahradí čekající kartu téhož balíku (třeba jiné účetní). */
    private const array REPLACING = ['export_id'];

    /** TODO(#746): text pro model bez evalu. */
    private const string DESCRIPTION = 'Pošle účetní e-mailem odkaz na podklady za jeden měsíc (vystavené doklady a náklady), když ti to řemeslník řekne („pošli účetní říjen“, „pošli balík účetní“). '
        .'Když měsíc neřekl a z rozhovoru neplyne, zeptej se ho. Bez vaší dohody, že je posíláš sama, neodejdou hned, až po jeho souhlasu. '.CardAnswerHints::ON_CARD_OR_HERE.' '
        .'Nejsou-li podklady ještě připravené, tenhle nástroj je začne připravovat a výsledek to řekne. Neříkej, že odešly, dokud to neříká výsledek.';

    /** TODO(#746): text pro model bez evalu. */
    private const array FIELDS = [
        'month' => 'Měsíc, za který podklady jsou, YYYY-MM.',
        'person_id' => 'Jen když je účetních víc: ID nebo adresa people/… té, kterou řemeslník vybral; jinak vynech.',
        'rebuild' => 'True, jen když řemeslník výslovně chce podklady sestavit znovu: něco přibylo, nebo mají odejít znovu, i když už jednou odešly. Jinak vynech.',
    ];

    /** TODO(#746): změna textu pro model bez evalu. */
    public const string NOT_SENT = 'Podklady účetní neodešly: ';

    /** TODO(#746): změna textu pro model bez evalu. */
    public const string INVALID_MONTH = 'takový měsíc v kalendáři není. Pošli měsíc jako YYYY-MM.';

    /** TODO(#746): změna textu pro model bez evalu. */
    public const string NO_ACCOUNTANT = 'žádnou účetní nemá řemeslník zapsanou. Zeptej se ho na její jméno a e-mail, zapiš ji přes record_person s rolí accountant a zavolej send_accountant_pack znovu.';

    /** TODO(#746): změna textu pro model bez evalu. */
    public const string WHICH = 'Zapsaných účetních je víc a podklady zatím neodešly. Zeptej se řemeslníka, které je poslat, a zavolej send_accountant_pack znovu s jejím person_id.';

    /** TODO(#746): změna textu pro model bez evalu. */
    public const string NOT_FOUND = 'účetní s tímhle person_id ve firmě není. Zavolej send_accountant_pack znovu bez person_id.';

    /** TODO(#746): změna textu pro model bez evalu. */
    public const string PREPARING = 'Podklady za %s se teprve připravují a účetní zatím nic neodešlo. Až budou hotové, řemeslníkovi přijde zpráva. '
        .'Řekni mu, že je připravuješ, a ať ti pak řekne, že je máš poslat; neslibuj, že odejdou samy. Pak zavolej send_accountant_pack znovu, už bez rebuild.';

    /** Fakt k výsledku: co v poslaném balíku chybí. TODO(#746): změna textu pro model bez evalu. */
    public const string GAPS = 'Co v podkladech není úplné: %s.';

    /** Co Bára s důvodem udělá, podle kódu odmítnutí. TODO(#746): změna textu pro model bez evalu. */
    public const array HINTS = [
        SendAccountantPackCommand::NO_EMAIL => ' Zeptej se řemeslníka na její e-mail, zapiš ho přes record_person a zavolej send_accountant_pack znovu.',
        SharePack::ALREADY_SENT => ' Řekni to řemeslníkovi. Chce-li je poslat znovu nebo někomu dalšímu, sestav nové s rebuild true.',
    ];

    private const string FAILED = 'Poslání podkladů účetní nešlo navrhnout';

    /** Klíč spuštění balíku odvozený z klíče volání: obnovený tah druhý nespustí. */
    private const string PACK_KEY = ':pack';

    public function __construct(private CommandCards $cards, private CardByAgreement $agreement, private Actions $actions) {}

    public function name(): string
    {
        return self::NAME;
    }

    public function definition(): Tool
    {
        return new Tool(self::NAME, self::DESCRIPTION, json_encode([
            'type' => 'object',
            'properties' => [
                'month' => ['type' => 'string', 'pattern' => '^\d{4}-\d{2}$', 'description' => self::FIELDS['month']],
                'person_id' => ['type' => 'string', 'description' => self::FIELDS['person_id']],
                'rebuild' => ['type' => 'boolean', 'description' => self::FIELDS['rebuild']],
            ],
            'required' => ['month'],
        ], StrictSchema::JSON_FLAGS));
    }

    public function riskType(): string
    {
        // Nástroj zakládá kartu; e-mail pošle až příkaz po souhlasu řemeslníka nebo dohody.
        return RaiseProposal::class;
    }

    /** Účetní není zákazník tahu: vybírá ji kód ve firmě tahu a dohodu o ní čte až příkaz karty. */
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
        $month = self::month($call);
        if ($month === null) {
            return ToolOutcome::error(self::NOT_SENT.self::INVALID_MONTH);
        }
        $settled = $this->agreement->resumed($run);
        if ($settled !== null) {
            return self::withFacts($settled, $run);
        }
        /** @var list<string>|null $replaced */
        $replaced = null;
        $outcome = $this->cards->raise($call, $run, function () use ($call, $run, $month, &$replaced): Deferral|ToolOutcome {
            $accountant = self::accountant($call);
            if ($accountant instanceof ToolOutcome) {
                return $accountant;
            }
            try {
                return $this->card($call, $run, $month, $accountant, $replaced);
            } catch (Rejection $rejection) {
                return self::refused($rejection);
            }
        }, self::FAILED, self::REPLACING, cardInResult: true);
        if ($replaced !== null) {
            return $this->prepare($run, $month, $replaced);
        }
        $card = CardInResult::cardOf($outcome, $run->turn->companyId);

        return self::withFacts(($card === null ? null : $this->agreement->decided($run, $card->id, $outcome->actionInvocationId)) ?? $outcome, $run);
    }

    /** Výsledek o kartě s tím, co v jejím balíku chybí; kartu vyřízenou dohodou řemeslník neviděl, proto i s tím, že měsíc neskončil. */
    private static function withFacts(ToolOutcome $outcome, ToolRun $run): ToolOutcome
    {
        $export = data_get(CardInResult::cardOf($outcome, $run->turn->companyId)?->payload, 'command.input.export_id');
        if (! is_string($export)) {
            return $outcome;
        }
        $facts = CompanyContext::run($run->turn->companyId, function () use ($outcome, $export): array {
            $pack = CompanyExport::query()->findOrFail($export);
            $gaps = PackGaps::of($pack);

            return [
                ...($outcome->waitingCardId === null && AccountantPack::beforeMonthEnd($pack) ? [SendAccountantPackCommand::BEFORE_MONTH_END] : []),
                ...($gaps === [] ? [] : [sprintf(self::GAPS, implode('; ', $gaps))]),
            ];
        });

        return $facts === [] ? $outcome : $outcome->saying(implode(' ', [$outcome->text, ...$facts]));
    }

    /**
     * Karta nad hotovým balíkem měsíce. Má-li se balík napřed připravit, vrátí prázdný výsledek a do `$replaced` dá čekající
     * karty balíku, který nový nahradí (jinak `null`). E-mail účetní se ověří napřed, ať se nečeká na balík, který není kam
     * poslat. Běží ve firmě tahu.
     *
     * @param  list<string>|null  $replaced
     *
     * @throws Rejection
     */
    private function card(ToolCall $call, ToolRun $run, LocalDate $month, Person $accountant, ?array &$replaced): Deferral|ToolOutcome
    {
        // Příkaz z kontejneru až při volání: registr nástrojů žije celý běh workeru, odeslání se skládá za běhu.
        $command = app(SendAccountantPackCommand::class);
        $email = $command->addressOf($accountant);
        $pack = CompanyExport::newest(ExportKinds::ACCOUNTANT, (string) $month->firstOfMonth());
        $rebuild = ($call->input['rebuild'] ?? false) === true;
        $outdated = $pack !== null && AccountantPack::outdated($pack);
        if ($pack !== null && ! $rebuild && ! $outdated) {
            SharePack::assertNotSent($pack->id);
        }
        $subject = app(TurnSubjects::class)->proposalSubjectOf($run->turn);
        if ($pack === null || $rebuild || $outdated || $pack->state !== CompanyExport::READY || $pack->expired()) {
            $waiting = $pack === null ? new Collection : CommandCards::pending($subject, SendAccountantPackCommand::NAME, ['export_id' => [$pack->id]]);
            $replaced = array_values($waiting->map(fn (Proposal $card): string => $card->id)->all());

            return new ToolOutcome('');
        }
        $input = ['export_id' => $pack->id, 'person_id' => $accountant->id, 'email' => $email];
        $command->validate($input, $subject);

        return new Deferral($subject, (string) $command->text($input), new CommandCall(SendAccountantPackCommand::NAME, $input));
    }

    /**
     * Spustí balík měsíce, nebo najde ten, který se už připravuje; měsíc bez dokladů i nákladů a budoucí měsíc balík nemá.
     * Čekající karty `$replaced` nad starším balíkem stáhne, ať po nich neodejdou podklady, které už neplatí.
     *
     * @param  list<string>  $replaced
     */
    private function prepare(ToolRun $run, LocalDate $month, array $replaced): ToolOutcome
    {
        foreach ($replaced as $card) {
            $withdrawn = $this->cards->withdrawn($run, $card, '');
            if ($withdrawn?->isError === true) {
                return $withdrawn;
            }
        }
        $started = $this->actions->run($run->actor(), new StartExport(ExportKinds::ACCOUNTANT, $month), $run->idempotencyKey.self::PACK_KEY);

        return $started->ok()
            ? ToolOutcome::fromAction($started, sprintf(self::PREPARING, PackClaim::spoken($month)))
            : ToolOutcome::fromAction($started, self::NOT_SENT.$started->reason);
    }

    /** Účetní z volání, nebo jediná zapsaná; jinak výsledek, na co se Bára zeptá. Běží ve firmě tahu. */
    private static function accountant(ToolCall $call): Person|ToolOutcome
    {
        if (is_string($call->input['person_id'] ?? null)) {
            // Že má roli účetní, ověří příkaz karty.
            return PersonTargets::byId($call)?->load('roles') ?? ToolOutcome::error(self::NOT_SENT.self::NOT_FOUND);
        }
        $people = PersonMerge::withoutMerged(Person::query()->with(['roles', 'identifiers']))
            ->whereHas('roles', fn (Builder $roles) => $roles->where('role', PersonRole::Accountant->value))->orderBy('id')->get()->all();

        return match (count($people)) {
            0 => ToolOutcome::error(self::NOT_SENT.self::NO_ACCOUNTANT),
            1 => $people[0],
            default => PersonTargets::unresolved(self::NAME, array_values($people), self::WHICH),
        };
    }

    private static function refused(Rejection $rejection): ToolOutcome
    {
        return ToolOutcome::error(self::NOT_SENT.$rejection->getMessage().(self::HINTS[$rejection->reasonCode] ?? ''));
    }

    private static function month(ToolCall $call): ?LocalDate
    {
        $month = $call->input['month'] ?? null;
        try {
            return is_string($month) ? LocalDate::fromString("{$month}-01") : null;
        } catch (InvalidArgumentException) {
            return null;
        }
    }
}
