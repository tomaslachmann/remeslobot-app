<?php

namespace App\Domain\HandoverProtocols\Actions;

use App\Domain\Actions\ActionContext;
use App\Domain\Actions\ActorKind;
use App\Domain\Actions\AggregateLookup;
use App\Domain\Actions\AggregateVersion;
use App\Domain\Actions\Ceiling\ConcernsCustomer;
use App\Domain\Actions\ConflictException;
use App\Domain\Actions\ExpectsVersion;
use App\Domain\Actions\LockedAggregate;
use App\Domain\Actions\PersonalInput;
use App\Domain\Actions\Rejection;
use App\Domain\Actions\Risk\CustomerNever\CustomerNever;
use App\Domain\Actions\Risk\FreeForUser\FreeForUser;
use App\Domain\Files\StoredFiles;
use App\Domain\HandoverProtocols\Content\HandoverContent;
use App\Domain\HandoverProtocols\Events\HandoverProtocolSigned;
use App\Domain\HandoverProtocols\HandoverProtocol;
use App\Domain\HandoverProtocols\Signing\HandoverSignatureRetention;
use App\Domain\HandoverProtocols\Signing\HandoverSignatures;
use App\Domain\Jobs\Actions\AdvanceJobStatus;
use App\Domain\Jobs\Job;
use App\Domain\Jobs\JobCustomer;
use App\Domain\Jobs\JobStatus;
use App\Domain\Jobs\JobStatusPolicy;
use Illuminate\Database\Eloquent\ModelNotFoundException;

/**
 * Podpis předávacího protokolu zákazníkem prstem na telefonu řemeslníka (#1951, story #55 UC-8). Podpis je soubor
 * zakázky; s ním se zapíše čas podpisu a protokol je od té chvíle neměnný (hlídá i databáze). Výhrada zákazníka
 * se zapíše do protokolu v témže kroku a podpis platí; poslaný text výhrad nahradí dosavadní, `null` je nechá
 * (API posílá celé znění výhrad, jak ho zákazník na obrazovce podepisuje; prázdné pole je `null`). Podpis dokončí zakázku přechodem {@see AdvanceJobStatus} v téže transakci (synchronní
 * projektor stavu zakázky, ADR 0038); už dokončenou zakázku protokol jen doloží a stav se nemění.
 *
 * Podepisuje se jen v aplikaci člena firmy: zákazník přes odkaz ani parťák sám ne (hranice v #1951). Podepsaný
 * protokol se nepodepíše znovu bez ohledu na verzi (druhý podpis je vždy odmítnutí, ne konflikt).
 */
final readonly class SignHandoverProtocol implements ConcernsCustomer, CustomerNever, ExpectsVersion, FreeForUser, PersonalInput
{
    /** Text odmítnutí druhého podpisu (kód {@see HandoverProtocol::SIGNED}). */
    public const string SIGNED_MESSAGE = 'Protokol už je podepsaný.';

    public const string TRADESMAN_ONLY = 'handover_sign_tradesman_only';

    public const string SIGNATURE_NOT_FOUND = 'handover_signature_not_found';

    public const string SIGNATURE_OF_OTHER_JOB = 'handover_signature_of_other_job';

    public const string NOT_A_SIGNATURE = 'handover_signature_invalid';

    public function __construct(
        public string $protocolId,
        public int $expectedVersion,
        public string $signatureFileId,
        public ?string $reservations = null,
    ) {}

    public function customerId(): string
    {
        return JobCustomer::of(AggregateLookup::find(HandoverProtocol::class, $this->protocolId)->job_id);
    }

    public static function personalInput(): array
    {
        return ['reservations'];
    }

    /**
     * @throws Rejection jinde než v aplikaci člena firmy, už podepsaný, soubor podpisu chybí nebo patří jinam,
     *                   výhrady mimo meze, zakázka ztracená nebo zrušená
     * @throws ConflictException protokol má jinou verzi, než volající viděl
     * @throws ModelNotFoundException cizí nebo neexistující protokol (404)
     */
    public function handle(ActionContext $context): array
    {
        if ($context->actor->kind !== ActorKind::Tradesman) {
            throw new Rejection(self::TRADESMAN_ONLY, 'Protokol podepisuje zákazník na telefonu řemeslníka v aplikaci.');
        }
        // Zámky v pořadí zakázka, protokol jako při založení; zakázka protokolu se nemění (trigger), čte se bez zámku.
        $job = LockedAggregate::find(Job::class, AggregateLookup::find(HandoverProtocol::class, $this->protocolId)->job_id);
        $protocol = LockedAggregate::find(HandoverProtocol::class, $this->protocolId);
        self::checkSignable($job, $protocol, $this->expectedVersion);
        $this->checkSignature($job->id);
        $reservations = $this->reservations === null
            ? $protocol->reservations
            : (new HandoverContent($protocol->work, $this->reservations))->checked($job->id)->reservations;

        // Verze se posune ještě u nepodepsaného řádku: podepsaný už databáze nezmění.
        AggregateVersion::advance($protocol, $this->expectedVersion);
        $protocol->fill(['reservations' => $reservations, 'signature_file_id' => strtolower($this->signatureFileId), 'signed_at' => now()])->save();
        $result = $protocol->recorded($context, HandoverProtocolSigned::class, [
            'signature_file_id' => $protocol->signature_file_id, 'has_reservations' => $reservations !== null,
        ]);
        if ($job->status !== JobStatus::Completed) {
            (new AdvanceJobStatus($job->id, JobStatus::Completed))->handle($context);
        }

        return $result;
    }

    /**
     * Jde protokol v této verzi podepsat? Podepsaný ne (bez ohledu na verzi), zastaralá verze je konflikt a zakázku,
     * kterou už nejde dokončit (ztracená, zrušená), podpis nedoloží. Totéž ověří {@see HandoverSignatures} před
     * uložením souboru, ať po marném podpisu nezůstane soubor navíc.
     *
     * @throws Rejection|ConflictException
     */
    public static function checkSignable(Job $job, HandoverProtocol $protocol, int $expectedVersion): void
    {
        if ($protocol->signed_at !== null) {
            throw new Rejection(HandoverProtocol::SIGNED, self::SIGNED_MESSAGE);
        }
        AggregateVersion::expect($protocol, $expectedVersion);
        $policy = app(JobStatusPolicy::class);
        if ($job->status !== JobStatus::Completed && ! $policy->allows($job->status, JobStatus::Completed)) {
            throw $policy->refusal($job->status, JobStatus::Completed);
        }
    }

    /**
     * Podpis je obrázek podpisu (třída uchování podpisu, ukládá ho jen API podpisu) u téže zakázky.
     *
     * @throws Rejection
     */
    private function checkSignature(string $jobId): void
    {
        if (! StoredFiles::exists($this->signatureFileId)) {
            throw new Rejection(self::SIGNATURE_NOT_FOUND, 'Podpis není mezi soubory firmy.');
        }
        if (StoredFiles::retentionClassOf($this->signatureFileId) !== HandoverSignatureRetention::NAME) {
            throw new Rejection(self::NOT_A_SIGNATURE, 'Podpisem může být jen obrázek podpisu zákazníka.');
        }
        if (StoredFiles::jobOf($this->signatureFileId) !== $jobId) {
            throw new Rejection(self::SIGNATURE_OF_OTHER_JOB, 'Podpis patří k jiné zakázce.');
        }
    }
}
