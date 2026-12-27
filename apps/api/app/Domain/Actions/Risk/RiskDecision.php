<?php

namespace App\Domain\Actions\Risk;

use App\Domain\Actions\Rejection;

/**
 * Rozhodnutí třídy rizika o akci jednoho aktéra: co se stane ({@see Verdict}), která třída
 * rozhodla a proč. Odmítnutí vrací `Actions::run` jako {@see Rejection} (422, ne 500).
 */
final readonly class RiskDecision
{
    /** Kód odmítnutí: zákazník (přes odkaz nebo přes text zprávy) tohle nesmí. */
    public const string FORBIDDEN_FOR_CUSTOMER = 'forbidden_for_customer';

    public function __construct(
        public Verdict $verdict,
        /** Jméno třídy rizika, která rozhodla. */
        public string $riskClass,
        /** Proč; u odmítnutí text pro člověka i pro model. */
        public ?string $reason = null,
        /** Stálý kód odmítnutí (jen u {@see Verdict::Reject}). */
        public ?string $code = null,
        /**
         * Rozhodla třída podle povolení oblasti, které řemeslník parťákovi dal? Výslovný příznak
         * pro strop verdiktu brány (#344, review L5), neodvozuje se z verdiktu.
         */
        public bool $granted = false,
    ) {}

    /** Totéž rozhodnutí jménem jiné třídy (třída, která rozhodnutí převzala od jiné). */
    public function as(string $riskClass): self
    {
        return new self($this->verdict, $riskClass, $this->reason, $this->code, $this->granted);
    }

    public static function execute(string $riskClass): self
    {
        return new self(Verdict::Execute, $riskClass);
    }

    public static function executeAndNotify(string $riskClass): self
    {
        return new self(Verdict::ExecuteAndNotify, $riskClass, 'Řemeslník oblast povolil: provede se a řemeslník se o tom dozví podle dohody.', granted: true);
    }

    public static function propose(string $riskClass): self
    {
        return new self(Verdict::Propose, $riskClass, 'Bez souhlasu řemeslníka se neprovede: vznikne návrh, který čeká na jeho rozhodnutí.');
    }

    public static function forbiddenForCustomer(string $riskClass): self
    {
        return new self(Verdict::Reject, $riskClass, 'Zákazník tohle změnit nesmí, ani přes odkaz, ani přes text zprávy.', self::FORBIDDEN_FOR_CUSTOMER);
    }

    public function stricterThan(self $other): bool
    {
        return $this->verdict->severity() > $other->verdict->severity();
    }

    /** Odmítnutí pro `Actions::run`, nebo `null`, když akce odmítnutá není. */
    public function refusal(): ?Rejection
    {
        return $this->verdict === Verdict::Reject
            ? new Rejection((string) $this->code, (string) $this->reason, ['risk_class' => $this->riskClass])
            : null;
    }
}
