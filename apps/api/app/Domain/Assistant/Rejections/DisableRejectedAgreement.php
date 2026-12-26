<?php

namespace App\Domain\Assistant\Rejections;

use App\Domain\Actions\Actions;
use App\Domain\Actions\Actor;
use App\Domain\Company\Company;
use App\Domain\Events\PreparesCue;
use App\Domain\Events\StoredEvent;
use App\Domain\Proposals\CitedAgreements;
use App\Domain\Proposals\Events\ProposalSettled;
use App\Domain\Proposals\Proposal;
use App\Domain\Proposals\SettlementOutcome;
use App\Domain\Rooms\Outbound\QuietHours;
use App\Domain\Rules\Actions\DisableRule;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\Bus;
use RuntimeException;

/**
 * Samovypnutí dohody (#1219, ADR 0044; zakladatel 4. 11. 2026: „Ponechat“, „Jen volné věty (Doporučeno)“): řemeslník
 * zahodil třetí krok za sebou, který vznikl podle téže verze dohody ({@see RejectionStreak::ofAgreement()}). Kód dohodu
 * vypne ({@see DisableRule}; druh, který se sám nevypíná, odmítne) a řekne to řemeslníkovi zprávou (`notice`) v jeho
 * rozhovoru s Bárou. Tam jde dohodu rovnou vrátit:
 * Bára zprávu vidí mezi nedávnými oznámeními a navrhne dohodu znovu (`propose_rule`), platí po potvrzení kartou.
 * Opačný směr k řadě zahozených návrhů téhož druhu ({@see RememberRejectedKind}).
 *
 * Zprávu dá {@see AnnounceDisabledAgreement}, v noci až v 6:00 (zakladatel 26. 12. 2026: „Ano, držet i je (Doporučeno)“, #2480).
 *
 * Běží jako příprava složky (`PreparesCue`) před myslícím tahem nad vyřízením karty: tah už vypnutou dohodu ve složce
 * nevidí a podle ní nejedná. Opakování události nic nezdvojí: akce i zpráva mají klíč podle verze dohody.
 */
final readonly class DisableRejectedAgreement implements PreparesCue
{
    /** Kolik zahozených kroků za sebou dohodu vypne. */
    public const int THRESHOLD = 3;

    public function __construct(
        private RejectionStreak $streak,
        private CitedAgreements $agreements,
        private Actions $actions,
    ) {}

    public function prepare(StoredEvent $event): void
    {
        /** @var array{outcome?: string} $payload */
        $payload = $event->payload;
        if (! $event->is(ProposalSettled::class) || ($payload['outcome'] ?? null) !== SettlementOutcome::Declined->value) {
            return;
        }
        $proposal = Proposal::query()->find($event->aggregateId);
        $folder = $proposal?->citedIn();
        if ($proposal === null || $proposal->rule_version_id === null || $folder === null) {
            return;
        }
        // Táž složka jako při založení karty (složka tahu, review #2090 S1), ať se ověří tatáž množina dohod.
        $rule = $this->agreements->cited($folder, $proposal->rule_version_id);
        if ($rule === null || $this->streak->ofAgreement($proposal, $event) < self::THRESHOLD) {
            return;
        }

        $result = $this->actions->run(Actor::system($event->companyId), new DisableRule((string) $rule->versionId), "rule-disabled:{$rule->versionId}");
        if (! $result->ok()) {
            // Druh mimo volné věty se nevypíná záměrně; jiné odmítnutí nesmí zastavit podněty firmy, ale ani zmizet bez stopy.
            if (($result->data['code'] ?? null) !== DisableRule::NOT_SELF_DISABLING) {
                report(new RuntimeException("Dohoda {$rule->versionId} se po zahozených krocích nevypnula: {$result->reason}"));
            }

            return;
        }
        $this->announce(new AnnounceDisabledAgreement($event->companyId, $proposal->id, (string) $rule->versionId));
    }

    /**
     * Dohoda se vypne hned, ale zpráva o tom v noci počká na ráno ({@see QuietHours::nightOver()}, #2480). Ve dne
     * běží přímo tady, bez fronty: selhání zopakuje konzument událostí.
     */
    private function announce(AnnounceDisabledAgreement $notice): void
    {
        $now = CarbonImmutable::now();
        $morning = QuietHours::nightOver(Company::current(), $now);
        $now->lessThan($morning) ? dispatch($notice->delay($morning)) : Bus::dispatchNow($notice);
    }
}
