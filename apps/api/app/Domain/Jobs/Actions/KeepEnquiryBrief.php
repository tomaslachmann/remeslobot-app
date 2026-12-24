<?php

namespace App\Domain\Jobs\Actions;

use App\Domain\Actions\Action;
use App\Domain\Actions\ActionContext;
use App\Domain\Actions\Ceiling\ConcernsCustomer;
use App\Domain\Actions\PersonalInput;
use App\Domain\Actions\Rejection;
use App\Domain\Actions\Risk\Free\Free;
use App\Domain\Jobs\Briefs\BriefSide;
use App\Domain\Jobs\Briefs\EnquiryBrief;
use App\Domain\Jobs\Events\JobBriefKept;
use App\Domain\Jobs\JobCustomer;
use App\Domain\Jobs\JobStatusPolicy;

/**
 * Přepíše celý zápis poptávky zakázky na straně `$side` (#1197, návrh #1196 §3.3, strany #1580: část pro zákazníka,
 * tu smí zákazník vidět, a zápis firmy, ten ne; strany se nepřepisují navzájem a volající stranu vždy říká): `about` je, o co jde, `open`, co je otevřené
 * a na kom to stojí (prázdné = nic). Text se nepřipisuje, nahrazuje; předchozí znění zůstává ve vstupu záznamu
 * příkazu. Kód text nečte ani neověřuje (ADR 0041), hlídá jen hranice: zakázka je rozdělaná, `about` není
 * prázdné a obě části mají strop délky, protože obsah řídí zákazník přes model. Stejný text znovu nic nemění.
 * Přepsání zapíše událost `job.brief_kept` bez textu ({@see JobBriefKept}): čtení zakázky v paměti nástrojů jí zastará (#1717).
 *
 * Zápis je podklad z rozhovoru: sám se nestane pamětí ani dohodou a cenu, čas ani slib nedokládá.
 * Zakázka jiného zákazníka pod stropem brány neprojde (`ConcernsCustomer`), zakázka jiné firmy je 404.
 * Třída rizika je volná: zápis bez dopadu ven.
 *
 * Text ve vstupu příkazu po výmazu člověka rediguje `JobsErasureStep` (#1570, ADR 0040).
 *
 * Odmítnutí: `job_closed`, `invalid_enquiry_brief`, `person_erased`.
 */
final readonly class KeepEnquiryBrief implements Action, ConcernsCustomer, Free, PersonalInput
{
    /** Strop každé části zápisu ve znacích. */
    public const int MAX_LENGTH = 1000;

    public function __construct(
        public string $jobId,
        public string $about,
        public string $open,
        public BriefSide $side,
    ) {}

    public static function personalInput(): array
    {
        return ['about', 'open'];
    }

    public function customerId(): string
    {
        return JobCustomer::of($this->jobId);
    }

    /** @throws Rejection */
    public function handle(ActionContext $context): array
    {
        $job = JobCustomer::lockForText($this->jobId, $this->about.$this->open);
        if (app(JobStatusPolicy::class)->isTerminal($job->status)) {
            throw new Rejection('job_closed', 'Uzavřená zakázka zápis poptávky nemá.');
        }
        [$about, $open] = [trim($this->about), trim($this->open)];
        if ($about === '' || mb_strlen($about) > self::MAX_LENGTH || mb_strlen($open) > self::MAX_LENGTH) {
            throw new Rejection('invalid_enquiry_brief', 'Zápis poptávky musí říct, o co jde, a každá jeho část má nejvýš '.self::MAX_LENGTH.' znaků.');
        }
        $brief = EnquiryBrief::ofJob($job->id, $this->side) ?? new EnquiryBrief(['job_id' => $job->id, 'side' => $this->side, 'version' => 0]);
        if ($brief->exists && $brief->about === $about && $brief->open === $open) {
            return ['job_id' => $job->id, 'version' => $brief->version];
        }
        $brief->fill(['about' => $about, 'open' => $open, 'version' => $brief->version + 1])->save();
        $context->record(JobBriefKept::class, $job->id, ['side' => $this->side->value]);

        return ['job_id' => $job->id, 'version' => $brief->version];
    }
}
