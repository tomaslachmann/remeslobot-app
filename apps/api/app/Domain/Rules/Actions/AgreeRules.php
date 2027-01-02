<?php

namespace App\Domain\Rules\Actions;

use App\Domain\Actions\Action;
use App\Domain\Actions\ActionContext;
use App\Domain\Actions\ActorKind;
use App\Domain\Actions\Ceiling\ConcernsCustomer;
use App\Domain\Actions\PersonalInput;
use App\Domain\Actions\Rejection;
use App\Domain\Actions\Risk\AlwaysConfirm\AlwaysConfirm;
use App\Domain\Rules\AgreementsChanged;
use App\Domain\Rules\Internal\RuleDraft;
use App\Domain\Rules\Internal\RuleLocks;
use App\Domain\Rules\Internal\RuleRecords;
use App\Domain\Rules\Kinds\RuleKind;
use App\Domain\Rules\Preview\AgreementPreview;
use App\Domain\Rules\Preview\CrossingDecision;
use App\Domain\Rules\Preview\PreviewedAgreement;

/**
 * Řemeslník potvrdil kartu dohod, jednu nebo víc (#2538): zapíšou se všechny, které vybral, nebo žádná. Každá odkazuje na
 * tutéž kartu. Dohoda, která už platí, se nezapíše znovu.
 *
 * Pod zámkem dohod firmy kartu složí znovu: když by teď řekla něco jiného, než co řemeslník viděl
 * ({@see AgreementPreview::basis()}), nebo by zbyl střet, o kterém nerozhodl, nezapíše nic.
 */
final readonly class AgreeRules implements Action, AlwaysConfirm, ConcernsCustomer, PersonalInput
{
    /**
     * @param  non-empty-list<AgreeRule>  $parts  všechny dohody karty
     * @param  list<int>|null  $chosen  pořadí dohod, které řemeslník vybral; `null` = všechny
     * @param  list<CrossingDecision>  $decisions  jak rozhodl střety
     * @param  string  $basis  otisk karty, kterou viděl
     */
    public function __construct(public array $parts, public ?array $chosen, public array $decisions, public string $basis) {}

    public static function personalInput(): array
    {
        return ['parts'];
    }

    /** Zákazník první dohody, která nějakého má; dohodu o vymazaném člověku odmítne každá sama. */
    public function customerId(): ?string
    {
        foreach ($this->parts as $part) {
            $customer = $part->customerId();
            if ($customer !== null) {
                return $customer;
            }
        }

        return null;
    }

    /**
     * @return array{rule_version_ids: list<string>}
     *
     * @throws Rejection `tradesman_only`, `rule_crossing_changed`, `signature_required`
     */
    public function handle(ActionContext $context): array
    {
        if ($context->actor->kind !== ActorKind::Tradesman || $context->actor->id === null) {
            throw new Rejection('tradesman_only', 'Dohodu potvrzuje jen řemeslník.');
        }
        // Rozsah člověka si bere jeho zámek, a ten jde před zámky dohod.
        RuleLocks::all($context, array_map(fn (AgreeRule $part): RuleKind => RuleDraft::from($part, $context->companyId())->kind, $this->parts));
        try {
            $card = AgreementPreview::of($this->parts, $this->chosen, $this->decisions);
        } catch (Rejection) {
            $card = null; // dohoda, kterou měla některá nahradit, už neplatí
        }
        if ($card?->basis() !== $this->basis || ! $card->isDecided()) {
            throw app(AgreementsChanged::class)->rejection('neuložila', 'neuložil');
        }

        return ['rule_version_ids' => RuleRecords::agreeTogether($context, array_map(fn (PreviewedAgreement $agreement): AgreeRule => $agreement->rule, array_values($card->written())))];
    }
}
