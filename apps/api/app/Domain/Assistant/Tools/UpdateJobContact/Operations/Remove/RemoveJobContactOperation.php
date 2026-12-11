<?php

namespace App\Domain\Assistant\Tools\UpdateJobContact\Operations\Remove;

use App\Domain\Ai\ToolCall;
use App\Domain\Assistant\Subjects\TurnSubjects;
use App\Domain\Assistant\Tools\CardAnswerHints\CardAnswerHints;
use App\Domain\Assistant\Tools\CommandCards\CommandCards;
use App\Domain\Assistant\Tools\Deferral;
use App\Domain\Assistant\Tools\PersonTargets;
use App\Domain\Assistant\Tools\RecordPerson\RecordPersonTool;
use App\Domain\Assistant\Tools\ToolOutcome;
use App\Domain\Assistant\Tools\ToolRun;
use App\Domain\Assistant\Tools\UpdateJobContact\Operations\JobContactOperation;
use App\Domain\Assistant\Tools\UpdateJobContact\UpdateJobContactTool;
use App\Domain\Jobs\Actions\RemoveJobContact;
use App\Domain\Jobs\Job;
use App\Domain\Jobs\JobContact;
use App\Domain\Proposals\Commands\RemoveJobContact\RemoveJobContactCommand;
use App\Domain\Proposals\Types\CommandCall;
use App\Support\Tenancy\CompanyContext;

/**
 * Operace `remove` (#1922, díl B z #1567, story #1562 UC-8): řemeslník řekne, že za zákazníka už někdo nepíše („Jana už
 * za něj nepíše“). {@see RemoveJobContact} je „na potvrzení, dokud řemeslník oblast nepovolí“ a bez oblasti, takže z Báry
 * vždy jde kartou: operace jen ověří, že člověk u zakázky kontaktní osobou je, a společnou kostrou {@see CommandCards}
 * založí kartu s odloženým příkazem {@see RemoveJobContactCommand}. Třída rizika nástroje zůstává (zápis i karta jsou pro
 * uživatele volné); odebrání provede až příkaz po souhlasu. V jednom rozhovoru čeká na tutéž dvojici zakázka a člověk
 * jedna karta. Zákazníkovi nic neodchází.
 */
final readonly class RemoveJobContactOperation implements JobContactOperation
{
    public const string NAME = 'remove';

    private const string FAILED = 'Odebrání nešlo navrhnout';

    /** Nová karta nahradí čekající kartu téže zakázky a téhož člověka. */
    private const array REPLACING = ['job_id', 'person_id'];

    /** TODO(#746): změna textu pro model bez evalu. */
    public const string NO_CONTACT = 'Nic se nenavrhlo: pošli contact_person_id člověka, který za zákazníka přestal psát (z hledání nebo ze záznamu zakázky).';

    /** `%s` je člověk a název zakázky. TODO(#746): změna textu pro model bez evalu. */
    public const string NOT_CONTACT = 'Nic se nezměnilo: %s kontaktní osobou zakázky „%s“ není. Řekni to řemeslníkovi.';

    public function __construct(private CommandCards $cards, private RemoveJobContactCommand $command) {}

    public function name(): string
    {
        return self::NAME;
    }

    /** TODO(#746): změna textu pro model bez evalu. */
    public function description(): string
    {
        return self::NAME.': odebere z zakázky kontaktní osobu z contact_person_id, když řemeslník řekne, že za zákazníka už nepíše; '
            .'kontaktní osoba se odebere až po jeho souhlasu. '.CardAnswerHints::ON_CARD_OR_HERE;
    }

    public function run(Job $job, ToolCall $call, ToolRun $run): ToolOutcome
    {
        return $this->cards->raise($call, $run, function () use ($job, $call, $run): Deferral|ToolOutcome {
            $contact = CompanyContext::run($run->turn->companyId, fn () => PersonTargets::byId($call, UpdateJobContactTool::CONTACT));
            if ($contact === null) {
                return ToolOutcome::error(self::NO_CONTACT);
            }
            $linked = CompanyContext::run($run->turn->companyId, fn (): bool => JobContact::query()->where('job_id', $job->id)->where('person_id', $contact->id)->exists());
            if (! $linked) {
                return new ToolOutcome(sprintf(self::NOT_CONTACT, RecordPersonTool::described($run, $contact->id), $job->title));
            }
            $input = ['job_id' => $job->id, 'person_id' => $contact->id];

            return new Deferral(app(TurnSubjects::class)->proposalSubjectOf($run->turn), (string) $this->command->text($input), new CommandCall(RemoveJobContactCommand::NAME, $input));
        }, self::FAILED, self::REPLACING, cardInResult: true);
    }
}
