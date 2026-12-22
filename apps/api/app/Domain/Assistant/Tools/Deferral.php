<?php

namespace App\Domain\Assistant\Tools;

use App\Domain\Assistant\Tools\CardByAgreement\CardByAgreement;
use App\Domain\Proposals\Subjects\SubjectRef;
use App\Domain\Proposals\Types\CommandCall;

/**
 * Volání nástroje jako odložený příkaz (ADR 0041: návrh je odložený příkaz): ke kterému
 * subjektu návrh patří, co řemeslník uvidí a co se po jeho souhlasu provede.
 */
final readonly class Deferral
{
    public function __construct(
        public SubjectRef $subject,
        /** Co volání udělá, česky pro řemeslníka (text návrhu i zprávy o provedení). */
        public string $summary,
        public CommandCall $command,
        /**
         * Nahradí karta čekající kartu téhož příkazu, dovolí-li to druh (brána „navrhni“, #1990)? `false`: nová
         * vznikne vedle čekající, třeba když model řekl, že čekající odpověď pořád platí (`waiting_reply_stands`).
         */
        public bool $replacesWaiting = true,
        /**
         * Rozhodne o kartě hned po založení dohoda (#1617)? Žádost o podpis pak s kartou nevznikne a založí ji nástroj, až
         * karta opravdu zůstane čekat na řemeslníka ({@see CardByAgreement::leftWaiting()}).
         */
        public bool $agreementFirst = false,
    ) {}
}
