<?php

namespace App\Domain\Proposals\Commands;

use App\Domain\Actions\Actor;
use App\Domain\Actions\Rejection;
use App\Domain\Actions\Result;
use App\Domain\Proposals\ProposalsServiceProvider;
use App\Domain\Proposals\Subjects\SubjectRef;
use App\Support\Registry\Named;

/**
 * Odložený příkaz schválení (ADR 0041: návrh je odložený příkaz): co se po souhlasu řemeslníka
 * deterministicky provede. Každý příkaz je modul v podsložce `Commands/<Příkaz>` registrovaný
 * pod {@see ProposalsServiceProvider::COMMANDS}; exekutor se podle příkazu nevětví. Aktéra,
 * a tím i vlastníka dat, kam se příkaz zapíše, volí modul, ne exekutor.
 */
interface DeferredCommand extends Named
{
    /**
     * Ověří vstup při vzniku návrhu, v kontextu jeho firmy: neplatný nebo neproveditelný
     * příkaz nesmí čekat na souhlas. Vstup musí patřit k subjektu návrhu.
     *
     * @param  array<string, mixed>  $input
     *
     * @throws Rejection `invalid_payload`, `invalid_subject`
     */
    public function validate(array $input, SubjectRef $subject): void;

    /**
     * Musí souhlas s příkazem podepsat zařízení (mění částku pro zákazníka, nejde vrátit)?
     * Platí bez ohledu na to, co při vzniku návrhu žádal volající. Když ano, {@see Actor()}
     * je `Actor::tradesman($command->companyId, $command->approvedBy)`, u změny jeho vlastních
     * dat `Actor::user($command->approvedBy)` (podpis patří jeho zařízení; exekutor to hlídá),
     * a vnitřní akce s `RequiresSignature` vrací ze
     * `signedMessage` {@see ApprovedCommand::signedMessage()} a spouští se s `$command->signature`.
     */
    public function requiresSignature(): bool;

    /**
     * Za koho se příkaz provede. Druh aktéra určuje vlastníka dat (ADR 0038): firemní aktér
     * (`Actor::assistant`, `Actor::tradesman`…) zapisuje do firmy, `Actor::user` do dat
     * uživatele, který souhlasil (`approvedBy`). Změna dat obou vlastníků jsou dva příkazy.
     */
    public function actor(ApprovedCommand $command): Actor;

    /**
     * Provede schválený příkaz jednou akcí `Actions::run($actor, …, $command->idempotencyKey)`,
     * takže opakované vyřízení ho neprovede dvakrát.
     *
     * Kontrakt: běží uvnitř transakce konzumenta logu (exekutor návrhů) spolu s posunem jeho
     * kurzoru. Dělá jen krátkou práci v databázi, žádný efekt mimo ni (zprávu, platbu, volání
     * API zařadí jako záznam, který odešle někdo jiný po commitu). Nehází: odmítnutí vrací
     * jako `Result`. Výjimka vrátí celou transakci a událost se zpracuje znovu.
     */
    public function execute(Actor $actor, ApprovedCommand $command): Result;
}
