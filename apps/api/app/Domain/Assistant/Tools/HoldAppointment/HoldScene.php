<?php

namespace App\Domain\Assistant\Tools\HoldAppointment;

use App\Domain\Assistant\AssistantTurn;
use App\Domain\Company\Membership;
use App\Domain\Company\MembershipState;
use App\Domain\Jobs\Job;
use App\Domain\Jobs\JobLookup;
use App\Domain\Rooms\RoomCustomer;
use App\Domain\Rooms\RoomMessage;
use LogicException;

/**
 * Pro koho a ke které zakázce se podrží: zákazník je zákazník místnosti tahu (G5, nikdy argument
 * modelu), zakázka jedna z jeho otevřených zakázek, nebo nová poptávka, a zdroj poptávky kanál
 * zprávy, na kterou tah odpovídá. Místnost bez člověka skončí předáním (G5).
 *
 * Termín udělá jediný aktivní člen firmy. Ve firmě s víc členy parťák nehádá, kdo pojede: termín
 * domluví řemeslník (předání).
 * TODO(#143): kterého člena parťák v rozhovoru se zákazníkem vybere, až firma má víc členů.
 */
final readonly class HoldScene
{
    public const string NO_CUSTOMER = 'Zákazník v místnosti není známý, termín mu podržet nejde. Nic se nepodrželo; termín domluví řemeslník.';

    public const string NO_WORKER = 'Firma má víc členů a není jasné, kdo termín udělá. Nic se nepodrželo; termín domluví řemeslník.';

    public const string NOT_OPEN_JOB = 'Zakázka není mezi otevřenými zakázkami zákazníka z místnosti. Nic se nepodrželo; přečti je nástrojem open_jobs a pošli ID odtud, nebo job_id null pro novou poptávku.';

    private function __construct(
        public string $customerId,
        public string $workerUserId,
        public ?string $jobId,
        public string $sourceChannel,
    ) {}

    /**
     * Scéna podržení, nebo instruktivní důvod pro model, proč podržet nejde. Čte ve firmě
     * z `CompanyContext::run()` volajícího.
     */
    public static function of(AssistantTurn $turn, HoldRequest $request): self|string
    {
        $customerId = RoomCustomer::of($turn->subjectId);
        if ($customerId === null) {
            return self::NO_CUSTOMER;
        }
        /** @var list<string> $workers */
        $workers = Membership::query()->where('state', MembershipState::Active->value)->pluck('user_id')->all();
        if (count($workers) !== 1) {
            return self::NO_WORKER;
        }
        $open = array_map(fn (Job $job) => $job->id, app(JobLookup::class)->forPerson($customerId));
        if ($request->jobId !== null && ! in_array(strtolower($request->jobId), $open, true)) {
            return self::NOT_OPEN_JOB;
        }
        $source = RoomMessage::query()->whereKey($turn->lastInputId)->value('channel');

        return new self($customerId, $workers[0], $request->jobId === null ? null : strtolower($request->jobId), is_string($source) ? $source : throw new LogicException('Vstup tahu nemá kanál.'));
    }
}
