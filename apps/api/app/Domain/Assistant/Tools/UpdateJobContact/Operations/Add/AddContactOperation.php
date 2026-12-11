<?php

namespace App\Domain\Assistant\Tools\UpdateJobContact\Operations\Add;

use App\Domain\Actions\Actions;
use App\Domain\Ai\ToolCall;
use App\Domain\Assistant\Tools\PersonTargets;
use App\Domain\Assistant\Tools\RecordPerson\RecordPersonTool;
use App\Domain\Assistant\Tools\ToolOutcome;
use App\Domain\Assistant\Tools\ToolRun;
use App\Domain\Assistant\Tools\UpdateJobContact\Operations\JobContactOperation;
use App\Domain\Assistant\Tools\UpdateJobContact\UpdateJobContactTool;
use App\Domain\Jobs\Actions\AddJobContact;
use App\Domain\Jobs\Job;
use App\Support\Tenancy\CompanyContext;

/**
 * Operace `add` (#1567, story #1562 UC-8): řemeslník řekne, že za zákazníka zakázky píše někdo jiný („za Nováka
 * u koupelny píše jeho žena Jana“), a Bára ho přidá jako kontaktní osobu zakázky ({@see AddJobContact}). Člověka
 * nezakládá: nového zapíše napřed `record_person` a operace dostane jeho ID v `contact_person_id`. Kdo už kontaktní
 * osobou je, nic nezmění; zákazníka zakázky akce odmítne (`contact_is_customer`) a model dostane důvod. Kontaktní osoba
 * roli zákazníka nedostává a zákazníkovi nic neodchází.
 */
final readonly class AddContactOperation implements JobContactOperation
{
    public const string NAME = 'add';

    /** TODO(#746): změna textu pro model bez evalu. */
    public const string NO_CONTACT = 'Nic se nepřidalo: pošli contact_person_id člověka, který za zákazníka píše (z hledání, ze záznamu nebo z výsledku '
        .RecordPersonTool::NAME.'). Když ho mezi lidmi firmy ještě nemáš, zapiš ho napřed přes '.RecordPersonTool::NAME.'.';

    /** `%s` je kontaktní osoba, název a ID zakázky. TODO(#746): změna textu pro model bez evalu. */
    public const string ADDED = 'Hotovo: %s je kontaktní osobou zakázky „%s“ (job_id %s). Zákazníkovi nic neodešlo.';

    /** TODO(#746): změna textu pro model bez evalu. */
    public const string ALREADY = '%s už kontaktní osobou zakázky „%s“ (job_id %s) je, nic se nezměnilo.';

    /** `%s` je důvod akce. TODO(#746): změna textu pro model bez evalu. */
    public const string REJECTED = 'Nic se nepřidalo: %s Řekni to řemeslníkovi.';

    public function __construct(private Actions $actions) {}

    public function name(): string
    {
        return self::NAME;
    }

    /** TODO(#746): změna textu pro model bez evalu. */
    public function description(): string
    {
        return self::NAME.': přidá k zakázce člověka z contact_person_id jako kontaktní osobu; nového člověka napřed zapiš přes '
            .RecordPersonTool::NAME.' a jeho person_id pošli v contact_person_id';
    }

    public function run(Job $job, ToolCall $call, ToolRun $run): ToolOutcome
    {
        $contact = CompanyContext::run($run->turn->companyId, fn () => PersonTargets::byId($call, UpdateJobContactTool::CONTACT));
        if ($contact === null) {
            return ToolOutcome::error(self::NO_CONTACT);
        }
        $result = $this->actions->run($run->actor(), new AddJobContact($job->id, $contact->id), $run->idempotencyKey);
        if (! $result->ok()) {
            return ToolOutcome::fromAction($result, sprintf(self::REJECTED, (string) $result->reason));
        }
        $text = ($result->data['added'] ?? false) === true ? self::ADDED : self::ALREADY;

        return ToolOutcome::fromAction($result, sprintf($text, RecordPersonTool::described($run, $contact->id), $job->title, $job->id));
    }
}
