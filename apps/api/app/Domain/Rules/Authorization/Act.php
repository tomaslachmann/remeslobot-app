<?php

namespace App\Domain\Rules\Authorization;

use App\Domain\Actions\Targets\Effect;
use App\Domain\Actions\Targets\Target;

/**
 * Úkon, o kterém rozhodují dohody ({@see Authorization::decide()}, ADR 0051). Popisuje skutečný účinek (komu co odejde
 * a čeho se týká), ne kontext přemýšlení. Skládá ho ten, kdo úkon provádí, z vlastních údajů; nikdy z textu.
 *
 * O entitách neví nic: čeho se úkon týká, říkají cíle ({@see Target}) a co k nim patří, moduly jejich typů. Činnost
 * z ADR 0051 přidá etapa, která ji začne číst.
 */
final readonly class Act
{
    /**
     * @param  list<Topic>  $topics
     * @param  list<Target>  $targets
     */
    public function __construct(
        public Effect $effect,
        public Initiator $initiator,
        /** Oblast typu úkonu, o jehož provedení se rozhoduje (z registru typů, nikdy od modelu); `null` u úkonu bez oblasti. */
        public ?string $area,
        /** Témata obsahu; prázdné, když se neví, o čem zpráva je. */
        public array $topics,
        /** Entity, kterých se úkon týká; prázdné u úkonu, který se týká jen firmy. */
        public array $targets,
        /** Chce úkon podpis řemeslníka? Pak ho povolí jen dohoda, kterou podepsal. */
        public bool $requiresSignedAgreement = false,
        public ?Consent $consent = null,
    ) {}

    /** Je to zpráva ven, kterou Bára zahájila sama? */
    public function initiatesMessage(): bool
    {
        return $this->effect === Effect::Outward && $this->initiator === Initiator::Assistant;
    }

    /** Je to odpověď zákazníkovi? */
    public function repliesToCustomer(): bool
    {
        return $this->effect === Effect::Outward && $this->initiator === Initiator::Customer;
    }

    /**
     * Témata, o kterých úkon mluví jistě: všechna jsou z kódu. `null`, když se neví, o čem je, nebo to u některého
     * tématu určil model.
     *
     * @return non-empty-list<string>|null
     */
    public function trustedTopics(): ?array
    {
        return $this->topics === [] || array_any($this->topics, fn (Topic $topic): bool => ! $topic->trusted)
            ? null
            : array_map(fn (Topic $topic): string => $topic->name, $this->topics);
    }
}
