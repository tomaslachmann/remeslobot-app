<?php

namespace App\Domain\Exports\Parts\Jobs;

use App\Domain\Actions\Actor;
use App\Domain\Drawer\Records\Jobs\JobsRecordKind;
use App\Domain\Drawer\Records\People\PeopleRecordKind;
use App\Domain\Exports\Archive\ExportArchive;
use App\Domain\Exports\Parts\ExportPart;
use App\Domain\Exports\Parts\RecordsFile;
use App\Domain\Jobs\Briefs\BriefSide;
use App\Domain\Jobs\Briefs\EnquiryBrief;
use App\Domain\Jobs\Job;
use App\Domain\Jobs\JobContact;
use App\Support\Time\Timezone;
use Illuminate\Database\Eloquent\Collection;

/**
 * Zakázky firmy v každém stavu, i založené omylem (#1621), `jobs.json`: s kontaktními osobami a oběma stranami zápisu
 * poptávky. Zakázce vymazaného zákazníka texty vyprázdnil krok výmazu (#296), tady se nic nedohledává.
 */
final readonly class JobsPart implements ExportPart
{
    public function name(): string
    {
        return 'jobs';
    }

    public function title(): string
    {
        return 'Zakázky';
    }

    public function write(Actor $system, ExportArchive $archive): void
    {
        $archive->addText('jobs.json', (new RecordsFile($system))->add(
            fn () => Job::query()->with('contacts'),
            function (Collection $jobs, Timezone $timezone): array {
                $ids = array_values($jobs->map(fn (Job $job) => $job->id)->all());
                $customerBriefs = EnquiryBrief::ofJobs($ids, BriefSide::Customer);
                $companyBriefs = EnquiryBrief::ofJobs($ids, BriefSide::Company);

                return array_values($jobs->map(fn (Job $job) => [
                    'address' => RecordsFile::address(JobsRecordKind::NAME, $job->id),
                    'title' => $job->title,
                    'status' => $job->status->value,
                    'close_reason' => $job->close_reason?->value,
                    'close_note' => $job->close_note,
                    'customer' => RecordsFile::address(PeopleRecordKind::NAME, $job->customer_person_id),
                    'contacts' => array_values($job->contacts->sortBy('id')->map(fn (JobContact $contact) => [
                        'person' => RecordsFile::address(PeopleRecordKind::NAME, $contact->person_id),
                        'note' => $contact->note,
                    ])->all()),
                    'job_site_address' => $job->job_site_address,
                    'source_channel' => $job->source_channel,
                    'enquiry_brief' => self::brief($customerBriefs[$job->id] ?? null),
                    'company_brief' => self::brief($companyBriefs[$job->id] ?? null),
                    'created_at' => RecordsFile::instant($job->created_at, $timezone),
                ])->all());
            },
        )->json());
    }

    /** @return array{about: string, open: string}|null */
    private static function brief(?EnquiryBrief $brief): ?array
    {
        return $brief === null ? null : ['about' => $brief->about, 'open' => $brief->open];
    }
}
