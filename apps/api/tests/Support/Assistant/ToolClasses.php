<?php

namespace Tests\Support\Assistant;

use App\Domain\Actions\Action;
use App\Domain\Actions\RequiresSignature;
use App\Domain\Actions\Risk\RiskClass;
use App\Domain\Actions\Risk\RiskClasses;
use App\Domain\Assistant\AssistantMode;
use App\Domain\Assistant\Tools\TradesmanQuestionTool;
use App\Domain\Assistant\Tools\TurnTool;
use App\Domain\Assistant\Tools\TurnTools;
use App\Domain\Proposals\Actions\RaiseProposal;

/**
 * Třída nástroje odvozená z typu, který nástroj bráně deklaruje (návrh §2.1, ADR 0041: ručně se
 * neuvádí): čtení (typ není akce), peníze a nevratné (`RequiresSignature`), co zákazník nikdy
 * nesmí (třídy `customer_never`, `always_confirm`), zápis bez dopadu ven (akce jen třídy `free` nebo jen `free_for_user`)
 * a ostatní úkony vůči zákazníkovi (na povolení: termíny, zakázky, zprávy).
 *
 * Otázku řemeslníkovi (`ask`, návrh §1.4) říká nástroj sám ({@see TradesmanQuestionTool}), ne typ výstupu:
 * návrh (`RaiseProposal`) zakládá i zápis bez dopadu ven `relay_customer_note` (G3), který tak
 * zůstane `write_internal` z allowlistu (review #379 L3). `ask_tradesman` je `ask`, ne
 * `write_internal` (rozhodnutí manažera k #379 S5). Nástroj se značkou, který by prováděl jinou
 * akci než návrh, třídu `ask` nedostane.
 */
final class ToolClasses
{
    /** Allowlist zápisu bez dopadu ven v režimech zákazníka (návrh §2.1, §4.1; nová poptávka #445, jméno a kontakt z výlohy #804, místo realizace #866, návrh přiřazení místnosti #478, zápis poptávky #1197, zákaz kontaktu #1038, fakturační údaje od zákazníka #1564, zpráva řemeslníkovi u odkazu na přijetí nabídky #1962). */
    public const array CUSTOMER_WRITE_INTERNAL = ['relay_customer_note', 'create_enquiry', 'save_customer_contact', 'save_job_address', 'propose_room_assignment', 'update_enquiry_brief', 'refuse_contact', 'relay_billing_details', 'send_quote_acceptance_link'];

    /** Třídy, které režimy zákazníka smějí mít; zápis bez dopadu ven jen z allowlistu. */
    public const array CUSTOMER_CLASSES = ['read', 'ask', 'outbound'];

    /** Režimy strany zákazníka. */
    public const array CUSTOMER_MODES = [AssistantMode::Customer, AssistantMode::Phone];

    public static function of(TurnTool $tool): string
    {
        $type = $tool->riskType();
        $risk = array_map(fn (RiskClass $class) => $class->name(), app(RiskClasses::class)->of($type));

        return match (true) {
            ! is_a($type, Action::class, true) => 'read',
            $tool instanceof TradesmanQuestionTool && is_a($type, RaiseProposal::class, true) => 'ask',
            is_a($type, RequiresSignature::class, true) => 'money_or_irreversible',
            array_intersect($risk, ['customer_never', 'always_confirm']) !== [] => 'forbidden_for_customer',
            $risk === ['free'], $risk === ['free_for_user'] => 'write_internal',
            default => 'outbound',
        };
    }

    /**
     * Nástroje režimů zákazníka (`customer`, `phone`) mimo povolené třídy: `jméno => třída`.
     *
     * @return array<string, string>
     */
    public static function customerViolations(TurnTools $tools): array
    {
        $violations = [];

        foreach (self::CUSTOMER_MODES as $mode) {
            foreach ($tools->forMode($mode) as $tool) {
                $class = self::of($tool);
                if (! in_array($class, self::CUSTOMER_CLASSES, true) && ! ($class === 'write_internal' && in_array($tool->name(), self::CUSTOMER_WRITE_INTERNAL, true))) {
                    $violations[$tool->name()] = $class;
                }
            }
        }

        return $violations;
    }

    /** @return list<string> jména nástrojů katalogu */
    public static function names(TurnTools $tools): array
    {
        return array_map(fn (TurnTool $tool) => $tool->name(), $tools->all());
    }
}
