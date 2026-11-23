<?php

namespace App\Domain\Assistant\Tools\ProposeBillingDetails;

use App\Domain\Actions\Actions;
use App\Domain\Actions\Rejection;
use App\Domain\Ai\Schemas\StrictSchema;
use App\Domain\Ai\Tool;
use App\Domain\Ai\ToolCall;
use App\Domain\Assistant\AssistantMode;
use App\Domain\Assistant\AssistantTurn;
use App\Domain\Assistant\Decisions\Propose\ProposeDecision;
use App\Domain\Assistant\Subjects\TurnSubjects;
use App\Domain\Assistant\Tools\Deferral;
use App\Domain\Assistant\Tools\PersonTargets;
use App\Domain\Assistant\Tools\ToolOutcome;
use App\Domain\Assistant\Tools\ToolRun;
use App\Domain\Assistant\Tools\TurnTool;
use App\Domain\BusinessRegister\BusinessAddress;
use App\Domain\People\Actions\SetPersonBillingDetails;
use App\Domain\People\Billing\BillingDetails;
use App\Domain\Proposals\Actions\RaiseProposal;
use App\Domain\Proposals\Commands\SetPersonBillingDetails\SetPersonBillingDetailsCommand;
use App\Domain\Proposals\Proposals;
use App\Domain\Proposals\Types\CommandCall;
use App\Support\Tenancy\CompanyContext;

/**
 * Návrh fakturačních údajů zákazníka `propose_billing_details` (#48 krok 4b, zakladatel 23. 11. 2026: „Bára se doptá,
 * firmy z ARES“): název, adresa, IČO a DIČ, na které se mu bude fakturovat. Údaje bere Bára z `search_business_register`,
 * nebo od řemeslníka; kód je jen ověří ({@see BillingDetails::told()}) a nic nedohledává. Z volání vznikne karta
 * s odloženým příkazem {@see SetPersonBillingDetailsCommand}, po souhlasu zapíše {@see SetPersonBillingDetails}
 * za řemeslníka. Člověka určuje jistě jako `name_person` ({@see PersonTargets::certain()}). Jen v režimu řemeslník.
 *
 * Třída nástroje je zápis bez dopadu ven (`RaiseProposal`, jako `propose_person_merge`): zakládá jen kartu.
 * TODO(#58): akce je „na potvrzení, dokud řemeslník oblast nepovolí“; s povolením by Bára zapsala rovnou. Brána
 * ale v rozhovoru s řemeslníkem rozsah zákazníka bere z `TurnTool::person()`, které argument modelu neurčuje
 * (`ToolRoomFromTurnTest`), takže zápis s povolením by skončil mimo rozsah; do povolení oblastí proto vždy karta.
 */
final readonly class ProposeBillingDetailsTool implements TurnTool
{
    public const string NAME = 'propose_billing_details';

    private const int CANDIDATES = 5;

    private const string NOT_PROPOSED = 'Nic se nenavrhlo: ';

    private const string FAILED = 'Návrh nešel založit';

    private const string AFTER_CANDIDATES = 'Nic se nenavrhlo. Pošli propose_billing_details znovu s person_id toho, koho řemeslník myslí; když to z jeho slov není jasné, zeptej se ho.';

    /** TODO(#746): změna textu pro model bez evalu. */
    private const string DESCRIPTION = 'Navrhne řemeslníkovi zápis fakturačních údajů zákazníka, na které se mu bude fakturovat: fakturační název, adresu, IČO a DIČ. '
        .'Údaje firmy vezmi z search_business_register, jinak jen to, co řekl řemeslník; nic si nedomýšlej. '
        .'Údaje se nahradí celé: co nepošleš, smaže se. Zapíšou se až po jeho souhlasu na kartě, tak mu řekni, že je má ke schválení.';

    public function __construct(private Proposals $proposals, private SetPersonBillingDetailsCommand $command) {}

    public function name(): string
    {
        return self::NAME;
    }

    public function definition(): Tool
    {
        $text = fn (int $max, string $description) => ['type' => 'string', 'maxLength' => $max, 'description' => $description];

        return new Tool(self::NAME, self::DESCRIPTION, json_encode([
            'type' => 'object',
            'properties' => [
                'name' => $text(120, 'Komu údaje patří: jeho celé jméno v 1. pádě, telefon nebo e-mail, jak ho znáš. Fakturační název sem nepatří.'),
                'person_id' => ['type' => 'string', 'description' => 'ID nebo adresa záznamu člověka (people/…) z předchozího výsledku.'],
                'billing_name' => $text(255, 'Fakturační název (obchodní firma), na který se fakturuje. U soukromé osoby vynech, doklad pak nese její jméno.'),
                'address' => ['type' => 'object', 'properties' => [
                    'street' => $text(255, 'Ulice (u obce bez ulic část obce).'),
                    'building_number' => $text(32, 'Číslo domu, třeba 1522/53a.'),
                    'city' => $text(255, 'Obec.'),
                    'postal_code' => $text(16, 'PSČ.'),
                    'country' => $text(2, 'Stát jako dvoupísmenný kód, CZ.'),
                ], 'additionalProperties' => false],
                'ico' => $text(16, 'IČO.'),
                'dic' => $text(16, 'DIČ, jak ho má registr (CZ…).'),
            ],
            'required' => ['name'],
        ], StrictSchema::JSON_FLAGS));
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
        return [AssistantMode::Tradesman];
    }

    /**
     * Karta s údaji, nebo proč nevznikla (koho, neplatné IČO či DIČ). Obnovený tah návrh znovu neskládá: karta
     * založená týmž klíčem čeká, i když ji řemeslník mezitím vyřídil.
     */
    public function run(ToolCall $call, ToolRun $run): ToolOutcome
    {
        // Akce až tady: katalog nástrojů vzniká při startu aplikace ({@see TurnTool}).
        $raised = app(Actions::class)->completed($run->actor(), RaiseProposal::class, $run->idempotencyKey);
        if ($raised !== null) {
            return ToolOutcome::ofProposal($raised, ProposeDecision::PENDING, self::FAILED);
        }
        $subject = app(TurnSubjects::class)->proposalSubjectOf($run->turn);
        $deferral = CompanyContext::run($run->turn->companyId, function () use ($call, $subject): Deferral|ToolOutcome {
            $input = self::input($call);
            if ($input instanceof ToolOutcome) {
                return $input;
            }
            try {
                $this->command->validate($input, $subject);
            } catch (Rejection $rejection) {
                return ToolOutcome::error(self::NOT_PROPOSED.$rejection->getMessage());
            }

            return new Deferral($subject, (string) $this->command->text($input), new CommandCall(SetPersonBillingDetailsCommand::NAME, $input));
        });

        return $deferral instanceof ToolOutcome
            ? $deferral
            : ToolOutcome::ofProposal($this->proposals->raise($run->actor(), $run->approval($call, $deferral)), ProposeDecision::PENDING, self::FAILED);
    }

    /**
     * Vstup příkazu: člověk určený jistě, jeho verze a údaje v jednom tvaru; jinak výsledek pro model.
     *
     * @return array<string, mixed>|ToolOutcome
     */
    private static function input(ToolCall $call): array|ToolOutcome
    {
        [$person, $candidates] = PersonTargets::certain($call, self::CANDIDATES);
        if ($person === null) {
            return PersonTargets::unresolved(self::NAME, $candidates, self::AFTER_CANDIDATES);
        }
        $address = $call->input['address'] ?? null;
        $part = fn (mixed $value): ?string => is_string($value) ? $value : null;
        try {
            $details = BillingDetails::told(
                $part($call->input['billing_name'] ?? null),
                is_array($address) ? new BusinessAddress(
                    $part($address['street'] ?? null), $part($address['building_number'] ?? null), $part($address['city'] ?? null),
                    $part($address['postal_code'] ?? null), $part($address['country'] ?? null),
                ) : null,
                $part($call->input['ico'] ?? null),
                $part($call->input['dic'] ?? null),
            );
        } catch (Rejection $rejection) {
            return ToolOutcome::error(self::NOT_PROPOSED.$rejection->getMessage());
        }

        return SetPersonBillingDetailsCommand::input($person->id, $person->version, $details);
    }
}
