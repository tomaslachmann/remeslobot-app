<?php

namespace App\Domain\Drawer;

use App\Domain\Drawer\Records\Agreements\AgreementsRecordKind;
use App\Domain\Drawer\Records\Costs\CostsRecordKind;
use App\Domain\Drawer\Records\CreditNotes\CreditNotesRecordKind;
use App\Domain\Drawer\Records\Documents\DocumentsRecordKind;
use App\Domain\Drawer\Records\Invoices\InvoicesRecordKind;
use App\Domain\Drawer\Records\Jobs\JobsRecordKind;
use App\Domain\Drawer\Records\Jobs\Sentences\JobSentences;
use App\Domain\Drawer\Records\Jobs\Sentences\Proposed\ProposedSentence;
use App\Domain\Drawer\Records\Jobs\Sentences\WaitingOnCustomer\WaitingOnCustomerSentence;
use App\Domain\Drawer\Records\Jobs\Sentences\WaitingOnYou\WaitingOnYouSentence;
use App\Domain\Drawer\Records\Memories\MemoriesRecordKind;
use App\Domain\Drawer\Records\Notebook\NotebookRecordKind;
use App\Domain\Drawer\Records\OutboundMessages\OutboundMessagesRecordKind;
use App\Domain\Drawer\Records\Papers\PapersRecordKind;
use App\Domain\Drawer\Records\Payments\PaymentsRecordKind;
use App\Domain\Drawer\Records\People\PeopleRecordKind;
use App\Domain\Drawer\Records\PriceList\PriceListRecordKind;
use App\Domain\Drawer\Records\Quotes\QuotesRecordKind;
use App\Domain\Drawer\Records\RecordKinds;
use App\Domain\Drawer\Records\Visits\VisitsRecordKind;
use App\Domain\Drawer\Sections\Agreements\AgreementsSection;
use App\Domain\Drawer\Sections\Days\DaysSection;
use App\Domain\Drawer\Sections\Documents\DocumentsSection;
use App\Domain\Drawer\Sections\Jobs\JobsSection;
use App\Domain\Drawer\Sections\Money\MoneySection;
use App\Domain\Drawer\Sections\Notebook\NotebookSection;
use App\Domain\Drawer\Sections\People\PeopleSection;
use App\Domain\Drawer\Sections\PriceList\PriceListSection;
use App\Domain\Drawer\Sections\Sections;
use App\Domain\Drawer\Sections\StepLog\StepLogSection;
use App\Support\Console\MaintenanceCommands;
use Illuminate\Contracts\Foundation\Application;
use Illuminate\Support\ServiceProvider;

/**
 * Modul šuplíku (#842): registr druhů záznamů. Druh je modul v podsložce `Records` a registruje
 * se tagem tady, jinde ho nikdo nejmenuje. Stejně tak přihrádky (#287) v podsložce `Sections`
 * a věty stavu zakázky (#949) v `Records/Jobs/Sentences`.
 */
final class DrawerServiceProvider extends ServiceProvider
{
    public const string RECORD_KINDS = 'drawer.record_kinds';

    public const string SECTIONS = 'drawer.sections';

    public const string JOB_SENTENCES = 'drawer.job_sentences';

    public function register(): void
    {
        // Devět přihrádek v pevném pořadí (vize 5.7, návrh 33). Pořadí je pořadí tady a nikdy se samo nemění.
        $this->app->tag([
            PeopleSection::class,
            JobsSection::class,
            DocumentsSection::class,
            MoneySection::class,
            DaysSection::class,
            NotebookSection::class,
            PriceListSection::class,
            AgreementsSection::class,
            StepLogSection::class,
        ], self::SECTIONS);
        Sections::bind($this->app, self::SECTIONS);

        $this->app->tag([PeopleRecordKind::class, JobsRecordKind::class, VisitsRecordKind::class, MemoriesRecordKind::class, PriceListRecordKind::class, InvoicesRecordKind::class, CostsRecordKind::class, QuotesRecordKind::class, CreditNotesRecordKind::class, PaymentsRecordKind::class, OutboundMessagesRecordKind::class, NotebookRecordKind::class, DocumentsRecordKind::class, AgreementsRecordKind::class, PapersRecordKind::class], self::RECORD_KINDS);
        // Registr má vlastní konstruktor (kontrola hranice druhů), proto vlastní továrna.
        $this->app->singleton(RecordKinds::class, fn (Application $app) => new RecordKinds($app->tagged(self::RECORD_KINDS)));

        // Pořadí je přednost: na tahu je řemeslník, pak zákazník s časem termínu, pak s nabídkou.
        $this->app->tag([WaitingOnYouSentence::class, ProposedSentence::class, WaitingOnCustomerSentence::class], self::JOB_SENTENCES);
        JobSentences::bind($this->app, self::JOB_SENTENCES);
    }

    /**
     * Start aplikace (HTTP, worker, příkaz) odmítne druh záznamu, který nechává pevnou hranici
     * `excluded()` mlčky prázdnou: registr se sestaví hned, ne až při prvním čtení. Vynechá jen
     * údržbové příkazy frameworku, aby šla aplikace nainstalovat a opravit
     * ({@see MaintenanceCommands}).
     */
    public function boot(): void
    {
        $this->app->booted(function (Application $app): void {
            if (MaintenanceCommands::running($app)) {
                return;
            }
            $app->make(RecordKinds::class);
        });
    }
}
