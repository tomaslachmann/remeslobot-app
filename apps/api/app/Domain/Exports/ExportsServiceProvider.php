<?php

namespace App\Domain\Exports;

use App\Domain\Events\EventsServiceProvider;
use App\Domain\Exports\Kinds\AccountantPack\AccountantPack;
use App\Domain\Exports\Kinds\AccountantPack\Monthly\MonthlyPackActivity;
use App\Domain\Exports\Kinds\AccountantPack\Monthly\MonthlyPackCommand;
use App\Domain\Exports\Kinds\AccountantPack\Monthly\MonthlyPackDelivery;
use App\Domain\Exports\Kinds\AccountantPack\PersonErasure\PacksErasureStep;
use App\Domain\Exports\Kinds\CompanyData\CompanyDataExport;
use App\Domain\Exports\Kinds\ExportKinds;
use App\Domain\Exports\Messages\PackLink;
use App\Domain\Exports\Messages\PackSentSubject;
use App\Domain\Exports\Messages\PackSentTemplate;
use App\Domain\Exports\Parts\Agreements\AgreementsPart;
use App\Domain\Exports\Parts\Appointments\AppointmentsPart;
use App\Domain\Exports\Parts\Calendar\CalendarPart;
use App\Domain\Exports\Parts\CompanyProfile\CompanyProfilePart;
use App\Domain\Exports\Parts\Conversation\ConversationPart;
use App\Domain\Exports\Parts\Costs\CostsPart;
use App\Domain\Exports\Parts\Documents\DocumentsPart;
use App\Domain\Exports\Parts\ExportParts;
use App\Domain\Exports\Parts\Files\FilesPart;
use App\Domain\Exports\Parts\HandoverProtocols\HandoverProtocolsPart;
use App\Domain\Exports\Parts\Jobs\JobsPart;
use App\Domain\Exports\Parts\Memories\MemoriesPart;
use App\Domain\Exports\Parts\Messages\MessagesPart;
use App\Domain\Exports\Parts\Notebook\NotebookPart;
use App\Domain\Exports\Parts\Papers\PapersPart;
use App\Domain\Exports\Parts\Payments\PaymentsPart;
use App\Domain\Exports\Parts\People\PeoplePart;
use App\Domain\Exports\Parts\PriceList\PriceListPart;
use App\Domain\Exports\Parts\QuotePdfs\QuotePdfsPart;
use App\Domain\Exports\Parts\Quotes\QuotesPart;
use App\Domain\People\PeopleServiceProvider;
use App\Domain\Rooms\RoomsServiceProvider;
use App\Domain\Rules\RulesServiceProvider;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Support\ServiceProvider;

/**
 * Modul exportu dat firmy (CONTEXT: Export, #71). Nová část je nový modul v `Parts/<Část>` a řádek tady,
 * nový druh exportu modul v `Kinds/<Druh>`.
 */
final class ExportsServiceProvider extends ServiceProvider
{
    public const string PARTS = 'exports.parts';

    public const string KINDS = 'exports.kinds';

    public function register(): void
    {
        $this->app->tag([DocumentsPart::class], self::PARTS);
        // Záznamy firmy jako JSON (#1621).
        $this->app->tag([PeoplePart::class, JobsPart::class, AppointmentsPart::class, CalendarPart::class, PriceListPart::class, AgreementsPart::class, MemoriesPart::class, CostsPart::class], self::PARTS);
        // Nabídky, platby, zprávy a Zápisník (#1622).
        $this->app->tag([QuotesPart::class, PaymentsPart::class, MessagesPart::class, NotebookPart::class], self::PARTS);
        // Údaje firmy a rozhovor řemeslníka s Bárou (#1622).
        $this->app->tag([CompanyProfilePart::class, ConversationPart::class], self::PARTS);
        // Předávací protokoly a dokumenty i se soubory (#1622).
        $this->app->tag([HandoverProtocolsPart::class, PapersPart::class], self::PARTS);
        // Nahrané soubory a PDF nabídek (#1622); jsou největší, proto až po záznamech.
        $this->app->tag([QuotePdfsPart::class, FilesPart::class], self::PARTS);
        ExportParts::bind($this->app, self::PARTS);
        $this->app->tag([CompanyDataExport::class, AccountantPack::class], self::KINDS);
        ExportKinds::bind($this->app, self::KINDS);
        // Balík každý měsíc sama od sebe jde vypnout dohodou (#2538).
        $this->app->tag([MonthlyPackActivity::class], RulesServiceProvider::ACTIVITIES);
        // Jak dopadl e-mail s balíkem (#2538).
        $this->app->tag([MonthlyPackDelivery::class], EventsServiceProvider::CONSUMERS);
        // Neodeslaný balík se výmazem člověka zahodí (ADR 0040).
        $this->app->tag([PacksErasureStep::class], PeopleServiceProvider::ERASURE_STEPS);
        // E-mail účetní s odkazem na balík (#1626).
        $this->app->tag([PackLink::class], RoomsServiceProvider::LINKS);
        $this->app->tag([PackSentTemplate::class], RoomsServiceProvider::TEMPLATES);
        $this->app->tag([PackSentSubject::class], RoomsServiceProvider::TEMPLATE_SUBJECTS);
    }

    public function boot(): void
    {
        // Balík pro účetní za uplynulý měsíc (#1625): každou hodinu, protože ráno má každé pásmo jindy.
        $this->callAfterResolving(Schedule::class, function (Schedule $schedule): void {
            $schedule->command(MonthlyPackCommand::class)->hourly()->onOneServer()->withoutOverlapping(10);
        });
        if ($this->app->runningInConsole()) {
            $this->commands([MonthlyPackCommand::class]);
        }
    }
}
