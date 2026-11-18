<?php

namespace App\Domain\Assistant\Tools\EnquiryOfTurn;

use App\Domain\Actions\Actions;
use App\Domain\Actions\Result;
use App\Domain\Assistant\Tools\CustomerJobs;
use App\Domain\Assistant\Tools\OpensEnquiry;
use App\Domain\Assistant\Tools\ToolRun;
use App\Domain\Assistant\Tools\TurnChannel;
use App\Domain\Company\Profile\TradesmanProfile;
use App\Domain\Jobs\Actions\OpenEnquiry;
use App\Domain\Rooms\RoomCustomer;
use App\Support\Tenancy\CompanyContext;

/**
 * Ke které zakázce zákazníka tah zapisuje a kdy se zakládá poptávka (#1188, návrh #1196 §3.1): jediné
 * místo pro všechny nástroje, které poptávku zakládají ({@see OpensEnquiry}), tedy novou poptávku,
 * podržení termínu a uložení adresy. Dřív si to každý určoval sám a upřesnění od zákazníka založilo
 * druhou poptávku na tutéž práci (zkouška scénáře 11, 18. 11. 2026).
 *
 * Pravidlo stojí na struktuře, ne na textu (ADR 0041). Zákazník je zákazník místnosti tahu, nikdy
 * argument modelu (zakladatel 9. 11. 2026 k #818: „Kód, chybějící založí“):
 * - nemá otevřenou zakázku: poptávka se založí (`jobId` je `null`);
 * - má jednu: je to ona;
 * - má jich víc: vybírá model (`job_id`) a kód ověří, že je mezi jeho otevřenými.
 *
 * Jinou práci téhož zákazníka založí jen nová poptávka s výslovným `separate_job` ({@see self::forNewWork()}).
 * Jestli jde o jinou práci, pozná model; kód chce jen, aby to řekl strukturovaně. Strop poptávek za den
 * hlídá akce {@see OpenEnquiry} pro každé založení.
 *
 * Obnovené volání, které už pod svým klíčem poptávku založilo, dostane `jobId` `null` i bez pohledu na dnešní
 * stav: ten by poptávku našel jako otevřenou zakázku a volání by ji pak nepřehrálo, takže by chyběla třeba
 * zpráva řemeslníkovi. Založení pod stejným klíčem ({@see self::open()}) vrátí původní výsledek.
 */
final readonly class EnquiryOfTurn
{
    public const string NO_CUSTOMER = 'Zákazník v místnosti není známý, k zakázce se nic zapsat nedá. Nic se nezapsalo ani nezaložilo; věc převezme řemeslník.';

    public const string NOT_OPEN_JOB = CustomerJobs::NOT_OPEN.' Nic se nezapsalo; přečti je nástrojem list_open_jobs a pošli job_id odtud.';

    public const string MANY_JOBS = 'Zákazník má víc otevřených zakázek. Nic se nezapsalo; přečti je nástrojem list_open_jobs a pošli job_id té, ke které žádost patří. '
        .'Když je to jiná práce než všechny, založ ji nejdřív přes create_enquiry se separate_job: true.';

    /**
     * @param  list<array{id: string, title: string, status: string, has_address: bool}>  $existing  otevřené zakázky,
     *                                                                                               kvůli kterým nová poptávka nevzniká ({@see self::forNewWork()})
     */
    private function __construct(
        public string $customerId,
        public ?string $jobId,
        public array $existing = [],
    ) {}

    /**
     * Zakázka, ke které volání zapisuje (`job_id` od modelu, nebo `null`), anebo instruktivní důvod pro model,
     * proč ji určit nejde. `$decided` je zakázka, kterou volání určilo už před pádem tahu (uložení adresy pod
     * svým klíčem): obnova ji bere místo dnešního stavu, který se mezitím mohl změnit (recenze #883, S2).
     */
    public static function of(ToolRun $run, string $enquiryKey, ?string $jobId, ?string $decided = null): self|string
    {
        $opened = self::openedEarlier($run, $enquiryKey);

        return CompanyContext::run($run->turn->companyId, function () use ($run, $opened, $jobId, $decided): self|string {
            $customerId = RoomCustomer::of($run->turn->subjectId);
            if ($customerId === null) {
                return self::NO_CUSTOMER;
            }
            if ($opened || $decided !== null) {
                return new self($customerId, $opened ? null : $decided);
            }
            $jobs = app(CustomerJobs::class);
            if ($jobId !== null) {
                $chosen = $jobs->openId($customerId, $jobId);

                return $chosen === null ? self::NOT_OPEN_JOB : new self($customerId, $chosen);
            }
            $open = $jobs->open($customerId);

            return count($open) > 1 ? self::MANY_JOBS : new self($customerId, $open[0]['id'] ?? null);
        });
    }

    /**
     * Nová práce zákazníka (`create_enquiry`): poptávka vznikne, když zákazník otevřenou zakázku nemá, nebo když
     * model výslovně řekl, že jde o jinou práci (`$separate`). Jinak `existing` nese jeho otevřené zakázky
     * a nic se nezakládá.
     */
    public static function forNewWork(ToolRun $run, string $enquiryKey, bool $separate): self|string
    {
        $opened = self::openedEarlier($run, $enquiryKey);

        return CompanyContext::run($run->turn->companyId, function () use ($run, $opened, $separate): self|string {
            $customerId = RoomCustomer::of($run->turn->subjectId);
            if ($customerId === null) {
                return self::NO_CUSTOMER;
            }
            $existing = $opened || $separate ? [] : app(CustomerJobs::class)->open($customerId);

            return new self($customerId, null, $existing);
        });
    }

    /**
     * Založí poptávku zákazníka tahu pod klíčem `$enquiryKey`; obnovené volání vrátí původní výsledek. Zdroj je
     * kanál zprávy, na kterou tah odpovídá. Název je od zákazníka přes model, proto ho volající čistí
     * ({@see TradesmanProfile::clean()}).
     */
    public function open(ToolRun $run, string $title, string $enquiryKey): Result
    {
        $channel = CompanyContext::run($run->turn->companyId, fn () => TurnChannel::of($run->turn));

        return app(Actions::class)->run($run->actor(), new OpenEnquiry($this->customerId, $title, $channel, $run->turn->subjectId, $run->turn->id), $enquiryKey);
    }

    /** Volání pod klíčem `$enquiryKey` už poptávku založilo (obnovený tah). */
    private static function openedEarlier(ToolRun $run, string $enquiryKey): bool
    {
        return app(Actions::class)->completed($run->actor(), OpenEnquiry::class, $enquiryKey) !== null;
    }
}
