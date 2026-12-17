<?php

namespace App\Domain\Proposals;

use App\Domain\Proposals\Actions\RaiseProposal;
use App\Domain\Proposals\Subjects\SubjectRef;
use App\Domain\Rules\RuleInEffect;

/**
 * Port: odkaz kroku na dohodu (`agreement_id`, #1219). Karta smí nést jen dohodu, kterou Bára dostala ve složce, podle
 * které jednala (složka tahu, jinak subjektu karty), a jen dokud platí (review #2090 S1): jinak by zahozené kroky
 * vypnuly dohodu jiného člověka nebo zakázky. Ověřuje se tam, kde karta vzniká ({@see RaiseProposal}); co je složka
 * subjektu, ví jen modul Assistant, který port implementuje.
 */
interface CitedAgreements
{
    /**
     * Dohoda s verzí `$versionId`, kterou Bára ve složce subjektu `$subject` (subjekt složky nebo karty) teď dostává, nebo `null` (nesmysl, cizí,
     * ukončená nebo nahrazená verze, dohoda jiného subjektu, subjekt bez složky). Čte ve firmě z `CompanyContext::run()`
     * volajícího.
     */
    public function cited(SubjectRef $subject, string $versionId): ?RuleInEffect;
}
