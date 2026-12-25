<?php

namespace App\Domain\Assistant\Tools\ExportCompanyData;

use App\Domain\Actions\Actions;
use App\Domain\Ai\Schemas\StrictSchema;
use App\Domain\Ai\Tool;
use App\Domain\Ai\ToolCall;
use App\Domain\Assistant\AssistantMode;
use App\Domain\Assistant\AssistantTurn;
use App\Domain\Assistant\Tools\Deferral;
use App\Domain\Assistant\Tools\ToolOutcome;
use App\Domain\Assistant\Tools\ToolRun;
use App\Domain\Assistant\Tools\TurnTool;
use App\Domain\Company\Company;
use App\Domain\Exports\Actions\StartExport;
use App\Domain\Exports\AnnounceExport;
use App\Domain\Exports\CompanyExport;
use App\Support\Tenancy\CompanyContext;
use App\Support\Time\SpokenTime;

/**
 * „Pošli mi všechna data“ `export_company_data(rebuild?)` (#1624, UC-2 story #72): spustí export všech dat firmy, nebo
 * řekne, že se už připravuje, a u hotového, kdy vznikl, kde a do kdy ho řemeslník stáhne. Ven nic nejde: archiv si
 * stáhne jen člen firmy v aplikaci. Krok v deníku a oznámení zapíše hotový export sám. Jen v režimu řemeslník.
 */
final readonly class ExportCompanyDataTool implements TurnTool
{
    public const string NAME = 'export_company_data';

    /** TODO(#746): text pro model bez evalu. */
    private const string DESCRIPTION = 'Připraví řemeslníkovi ke stažení všechna data jeho firmy (doklady, nabídky, zakázky, lidi, zprávy a soubory), když si o ně řekne („pošli mi všechna data“). '
        .'Nikomu nic neposílá, stáhne si je jen on v aplikaci. Když chce jen něco z nich, třeba jednu fakturu nebo podklady pro účetní, tohle nevolej. '
        .'Neříkej, že jsou data hotová, dokud to neříká výsledek.';

    /** TODO(#746): text pro model bez evalu. */
    private const string REBUILD = 'True, jen když řemeslník výslovně chce data připravit znovu, třeba proto, že něco přibylo. Jinak vynech.';

    /** TODO(#746): text pro model bez evalu. */
    public const string STARTED = 'Data se připravují. Až budou hotová, řemeslníkovi přijde zpráva a stáhne si je v Šuplíku dole u „Odnes si všechno“. Řekni mu, že je připravuješ.';

    /** TODO(#746): text pro model bez evalu. */
    public const string RUNNING = 'Data se už připravují, podruhé se to nespustilo. Až budou hotová, řemeslníkovi přijde zpráva a stáhne si je v Šuplíku dole u „Odnes si všechno“. Řekni mu, že je už chystáš.';

    /** TODO(#746): text pro model bez evalu. */
    public const string READY = 'Data jsou připravená, vznikla %s. Řemeslník si je stáhne v Šuplíku dole u „Odnes si všechno“; ke stažení přestanou být %s.';

    /** TODO(#746): text pro model bez evalu. */
    public const string NOT_STARTED = 'Data se nepřipravují: ';

    public function __construct(private Actions $actions) {}

    public function name(): string
    {
        return self::NAME;
    }

    public function definition(): Tool
    {
        return new Tool(self::NAME, self::DESCRIPTION, json_encode([
            'type' => 'object',
            'properties' => ['rebuild' => ['type' => 'boolean', 'description' => self::REBUILD]],
        ], StrictSchema::JSON_FLAGS));
    }

    public function riskType(): string
    {
        return StartExport::class;
    }

    public function person(ToolCall $call, AssistantTurn $turn): ?string
    {
        return null;
    }

    public function defer(ToolCall $call, ToolRun $run): ?Deferral
    {
        return null;
    }

    public function modes(): array
    {
        return [AssistantMode::Tradesman];
    }

    public function run(ToolCall $call, ToolRun $run): ToolOutcome
    {
        $ready = ($call->input['rebuild'] ?? false) === true ? null : self::ready($run);
        if ($ready !== null) {
            return new ToolOutcome($ready);
        }
        $started = $this->actions->run($run->actor(), new StartExport, $run->idempotencyKey);
        if (! $started->ok()) {
            return ToolOutcome::fromAction($started, self::NOT_STARTED.$started->reason);
        }

        // Export mohl mezitím doběhnout: souběžný, nebo spuštěný tímhle voláním před pádem tahu.
        return ToolOutcome::fromAction($started, self::ready($run) ?? ($started->data['started'] === true ? self::STARTED : self::RUNNING));
    }

    /** Co říct o hotovém exportu, který jde ještě stáhnout; jinak `null`. */
    private static function ready(ToolRun $run): ?string
    {
        return CompanyContext::run($run->turn->companyId, function (): ?string {
            $export = CompanyExport::newest();

            return $export?->ready_at !== null && $export->expires_at !== null && $export->downloadable()
                ? sprintf(self::READY, SpokenTime::on($export->ready_at, Company::current()->timezone), SpokenTime::on($export->expires_at, Company::current()->timezone)).($export->missing > 0 ? AnnounceExport::READY_INCOMPLETE : '')
                : null;
        });
    }
}
