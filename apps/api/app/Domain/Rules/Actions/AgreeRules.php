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
use App\Domain\Rules\Combined\CombinedAgreements;
use App\Domain\Rules\Combined\CombinedCard;
use App\Domain\Rules\Combined\CombinedPart;
use App\Domain\Rules\Internal\RuleDraft;
use App\Domain\Rules\Internal\RuleLocks;
use App\Domain\Rules\Internal\RuleRecords;
use App\Domain\Rules\Kinds\RuleKind;

/**
 * Řemeslník potvrdil víc dohod z jedné karty (#2538): zapíšou se všechny, které vybral, nebo žádná. Každá vznikne stejnou
 * cestou jako jediná ({@see AgreeRule}, {@see RuleRecords}) a odkazuje na tutéž kartu. Část, která už platí, se nezapíše.
 *
 * Pod zámkem dohod firmy kartu složí znovu: když mezitím vznikla, změnila se nebo skončila dohoda, na které stojí
 * ({@see CombinedCard::basis()}), nezapíše nic. Karta drží pohromadě, proto rozhoduje i část, kterou nevybral.
 */
final readonly class AgreeRules implements Action, AlwaysConfirm, ConcernsCustomer, PersonalInput
{
    /**
     * @param  list<AgreeRule>  $parts  všechny části karty
     * @param  list<int>  $chosen  pořadí částí, které řemeslník vybral
     * @param  string  $basis  otisk dohod, nad kterými karta vznikla
     */
    public function __construct(public array $parts, public array $chosen, public string $basis) {}

    public static function personalInput(): array
    {
        return ['parts'];
    }

    /** Zákazník první části, která nějakého má; dohodu o vymazaném člověku odmítne každá část sama. */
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
     * @throws Rejection `tradesman_only`, `rule_crossing_changed`
     */
    public function handle(ActionContext $context): array
    {
        if ($context->actor->kind !== ActorKind::Tradesman || $context->actor->id === null) {
            throw new Rejection('tradesman_only', 'Dohodu potvrzuje jen řemeslník.');
        }
        // Rozsah člověka si bere jeho zámek, a ten jde před zámky dohod jako u jediné dohody.
        $kinds = array_map(fn (AgreeRule $part): RuleKind => RuleDraft::from($part, $context->companyId())->kind, $this->parts);
        RuleLocks::all($context, $kinds);
        try {
            $card = app(CombinedAgreements::class)->of($this->parts);
        } catch (Rejection) {
            $card = null; // dohoda, kterou část měla nahradit, už neplatí
        }
        if ($card?->basis() !== $this->basis || array_diff($this->chosen, $card->optional()) !== [] || $this->chosen === []) {
            throw app(AgreementsChanged::class)->rejection('neuložila', 'neuložil');
        }

        return ['rule_version_ids' => $this->write($context, $card)];
    }

    /**
     * @return list<string>
     *
     * @throws Rejection
     */
    private function write(ActionContext $context, CombinedCard $card): array
    {
        // O těchhle verzích rozhodla některá část karty: jiná část je neukončí, ani právě zapsanou.
        $spares = array_values(array_filter(array_merge(...array_map(fn (CombinedPart $part): array => [$part->rule->supersedes, $part->holds ? $part->basis : null], $card->parts))));
        $written = [];
        foreach ($this->chosen as $i) {
            $rule = $card->parts[$i]->rule;
            $draft = RuleDraft::from($rule, $context->companyId(), $context->signedBy);
            $written[] = ($rule->supersedes === null
                ? RuleRecords::agree($context, $draft, $rule->ends, [...$spares, ...$written])
                : RuleRecords::supersede($context, $draft, $rule->supersedes, $rule->ends, [...$spares, ...$written]))['rule_version_id'];
        }

        return $written;
    }
}
