<?php

namespace App\Domain\Rules\Authorization;

/**
 * Úkon, o kterém rozhodují dohody ({@see Authorization::decide()}, ADR 0051). Popisuje skutečný účinek (komu co odejde
 * a čeho se týká), ne kontext přemýšlení. Skládá ho ten, kdo úkon provádí, z vlastních údajů; nikdy z textu.
 *
 * Nese jen pole, která dnes některý druh dohod čte. Činnost z ADR 0051 přidá etapa, která ji začne číst.
 */
final readonly class Act
{
    /** @param  list<string>  $others */
    private function __construct(
        public ActEffect $effect,
        public ActInitiator $initiator,
        /** Oblast typu úkonu, o jehož provedení se rozhoduje (z registru typů, nikdy od modelu); `null` u úkonu bez oblasti. */
        public ?string $area,
        /** Téma obsahu (oblast, o které zpráva mluví), nebo `null`, když se neví. */
        public ?string $topic,
        /** Je téma z kódu (šablona)? Téma, které u vlastního textu určil model, důvěryhodné není: drží ho každý zákaz. */
        public bool $topicTrusted,
        /** Zákazník, kterého se úkon týká (zákazník místnosti nebo záznamu); `null` u úkonu bez člověka. */
        public ?string $customerId,
        /** Další dotčení lidé v pořadí od příjemce: kontaktní osoba, které zpráva jde, zákazník, za kterého příjemce píše. */
        public array $others,
        /** Zakázka ze záznamu, o kterém úkon je; patří k `$customerId`. */
        public ?string $jobId,
        /** Chce úkon podpis řemeslníka? Pak ho povolí jen dohoda, kterou podepsal. */
        public bool $needsSignedAgreement,
        /**
         * Ví se, které zakázky se úkon týká (`$jobId`, nebo záznam bez zakázky)? Když ne, může se týkat kterékoli otevřené
         * zakázky zákazníka a Bára nezíská vyšší samostatnost, než jakou má u nejpřísnější z nich (ADR 0051, invariant 2).
         */
        public bool $scopeCertain = true,
        /**
         * Souhlas řemeslníka s touhle jednou zprávou (ADR 0051, `consent`: `one_message`): zákaz, který dal on, ji nedrží.
         * Váže se na zprávu, ke které vznikl; dává ho ten, kdo zprávu nese, nikdy model.
         */
        public bool $releasedByMember = false,
    ) {}

    /**
     * Úkon, o kterém brána rozhoduje, jestli ho Bára smí provést bez ptaní: zápis v systému v oblasti `$area`. Zprávu,
     * která z něj vznikne, posoudí odchozí zprávy jako vlastní úkon ({@see self::initiatedMessage()}). Zakázku brána
     * nezná (ptá se podle zákazníka), proto je rozsah nejistý.
     */
    public static function ofArea(string $area, ?string $customerId, bool $needsSignedAgreement = false): self
    {
        return new self(ActEffect::Internal, ActInitiator::Assistant, $area, null, false, $customerId, [], null, $needsSignedAgreement, scopeCertain: false);
    }

    /**
     * Zpráva zákazníkovi, kterou Bára zahajuje sama. `$area` je oblast typu, když se rozhoduje i o tom, jestli ji smí
     * poslat bez ptaní; zpráva, která už vznikla (fronta), ji nemá a ptá se jen, jestli ji nedrží zákaz
     * ({@see Decision::unvoiced()}).
     *
     * @param  list<string>  $others
     */
    public static function initiatedMessage(?string $area, ?string $topic, bool $topicTrusted, ?string $customerId, array $others = [], ?string $jobId = null, bool $needsSignedAgreement = false): self
    {
        return new self(ActEffect::Outward, ActInitiator::Assistant, $area, $topic, $topicTrusted, $customerId, $others, $jobId, $needsSignedAgreement);
    }

    /**
     * Bářina odpověď zákazníkovi, který napsal nebo volal.
     *
     * @param  list<string>  $others
     */
    public static function reply(?string $customerId, array $others = []): self
    {
        return new self(ActEffect::Outward, ActInitiator::Customer, null, null, false, $customerId, $others, null, false);
    }

    /** Týž úkon, u kterého se neví, které zakázky zákazníka se týká: zpráva bez záznamu a bez zakázky. */
    public function withUncertainScope(): self
    {
        return new self($this->effect, $this->initiator, $this->area, $this->topic, $this->topicTrusted, $this->customerId, $this->others, $this->jobId, $this->needsSignedAgreement, false, $this->releasedByMember);
    }

    /** Týž úkon se souhlasem řemeslníka pro tuhle jednu zprávu ({@see self::$releasedByMember}). */
    public function withMemberRelease(): self
    {
        return new self($this->effect, $this->initiator, $this->area, $this->topic, $this->topicTrusted, $this->customerId, $this->others, $this->jobId, $this->needsSignedAgreement, $this->scopeCertain, true);
    }

    /** Je to zpráva ven, kterou Bára zahájila sama? */
    public function initiatesMessage(): bool
    {
        return $this->effect === ActEffect::Outward && $this->initiator === ActInitiator::Assistant;
    }

    /** Je to odpověď zákazníkovi? */
    public function repliesToCustomer(): bool
    {
        return $this->effect === ActEffect::Outward && $this->initiator === ActInitiator::Customer;
    }
}
