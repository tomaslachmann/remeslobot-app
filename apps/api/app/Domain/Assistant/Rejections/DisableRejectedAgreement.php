<?php

namespace App\Domain\Assistant\Rejections;

use App\Domain\Actions\Actions;
use App\Domain\Actions\Actor;
use App\Domain\Company\Membership;
use App\Domain\Company\Persona\AssistantPersonas;
use App\Domain\Events\PreparesCue;
use App\Domain\Events\StoredEvent;
use App\Domain\Proposals\CitedAgreements;
use App\Domain\Proposals\Events\ProposalSettled;
use App\Domain\Proposals\Proposal;
use App\Domain\Proposals\SettlementOutcome;
use App\Domain\Proposals\Subjects\Conversation\ConversationSubject;
use App\Domain\Proposals\Types\Notice\NoticeOnce;
use App\Domain\Rules\Actions\DisableRule;
use App\Domain\Rules\RuleInEffect;
use RuntimeException;

/**
 * Samovypnutí dohody (#1219, ADR 0044; zakladatel 4. 11. 2026: „Ponechat“, „Jen volné věty (Doporučeno)“): řemeslník
 * zahodil třetí krok za sebou, který vznikl podle téže verze dohody ({@see RejectionStreak::ofAgreement()}). Kód dohodu
 * vypne ({@see DisableRule}; druh, který se sám nevypíná, odmítne) a řekne to řemeslníkovi zprávou (`notice`) v jeho
 * rozhovoru s Bárou, nikdy v místnosti zákazníka (review #2090 S4): tomu, kdo třetí krok zahodil, a když už není
 * členem, nejstaršímu vlastníkovi jako porada ({@see Membership::eldestOwner()}). Tam jde dohodu rovnou vrátit:
 * Bára zprávu vidí mezi nedávnými oznámeními a navrhne dohodu znovu (`propose_rule`), platí po potvrzení kartou.
 * Opačný směr k řadě zahozených návrhů téhož druhu ({@see RememberRejectedKind}).
 *
 * Zpráva přijde hned i v noci: odpovídá na třetí „ne“, které řemeslník právě řekl (#2480, ADR 0044).
 *
 * Běží jako příprava složky (`PreparesCue`) před myslícím tahem nad vyřízením karty: tah už vypnutou dohodu ve složce
 * nevidí a podle ní nejedná. Opakování události nic nezdvojí: akce i zpráva mají klíč podle verze dohody.
 */
final readonly class DisableRejectedAgreement implements PreparesCue
{
    /** Kolik zahozených kroků za sebou dohodu vypne. */
    public const int THRESHOLD = 3;

    /** Zpráva řemeslníkovi; [ženský, mužský tvar Báry] × [tyká, vyká], `%s` je věta dohody. TODO(#746): text bez evalu. */
    public const array TEXT = [
        ['Přestávám se řídit dohodou „%s“: co jsem podle ní třikrát po sobě navrhla, ani jednou se ti nehodilo. Když ji budeš chtít zpátky, stačí říct.',
            'Přestávám se řídit dohodou „%s“: co jsem podle ní třikrát po sobě navrhla, ani jednou se vám nehodilo. Když ji budete chtít zpátky, stačí říct.'],
        ['Přestávám se řídit dohodou „%s“: co jsem podle ní třikrát po sobě navrhl, ani jednou se ti nehodilo. Když ji budeš chtít zpátky, stačí říct.',
            'Přestávám se řídit dohodou „%s“: co jsem podle ní třikrát po sobě navrhl, ani jednou se vám nehodilo. Když ji budete chtít zpátky, stačí říct.'],
    ];

    public function __construct(
        private RejectionStreak $streak,
        private CitedAgreements $agreements,
        private Actions $actions,
        private NoticeOnce $notices,
        private AssistantPersonas $personas,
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
        $recipient = $this->recipient($event->companyId, $proposal);
        if ($recipient !== null) {
            $this->notices->raise($event->companyId, ConversationSubject::NAME, $recipient, "rule-disabled-notice:{$rule->versionId}", fn (): string => $this->text($event->companyId, $rule));
        }
    }

    /** Čí rozhovor zprávu dostane: kdo třetí krok zahodil, jinak nejstarší vlastník; firma bez člena nikoho nemá. */
    private function recipient(string $companyId, Proposal $declined): ?string
    {
        $decider = $declined->answered_by === null ? null : Membership::activeFor($declined->answered_by)?->user_id;

        return is_string($decider) ? strtolower($decider) : Membership::eldestOwner($companyId);
    }

    private function text(string $companyId, RuleInEffect $rule): string
    {
        $persona = $this->personas->of($companyId);
        $text = $persona->tradesmanAddress->pick($persona->gender->pick(self::TEXT[0][0], self::TEXT[1][0]), $persona->gender->pick(self::TEXT[0][1], self::TEXT[1][1]));

        return sprintf($text, rtrim($rule->sentence, '.'));
    }
}
