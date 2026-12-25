<?php

namespace App\Domain\Assistant\Tools\PrepareAccountantPack;

use App\Domain\Ai\Schemas\StrictSchema;
use App\Domain\Ai\Tool;
use App\Domain\Ai\ToolCall;
use App\Domain\Assistant\AssistantMode;
use App\Domain\Assistant\AssistantTurn;
use App\Domain\Assistant\Tools\Deferral;
use App\Domain\Assistant\Tools\MonthPack\MonthPack;
use App\Domain\Assistant\Tools\ToolOutcome;
use App\Domain\Assistant\Tools\ToolRun;
use App\Domain\Assistant\Tools\TurnTool;
use App\Domain\Exports\Actions\StartExport;
use App\Domain\Exports\CompanyExport;
use App\Domain\Exports\Kinds\ExportKinds;
use App\Domain\Exports\Messages\PackClaim;
use App\Support\Tenancy\CompanyContext;
use App\Support\Time\LocalDate;

/**
 * „Udělej mi balík za září“ `prepare_accountant_pack(month, rebuild?)` (#1624, UC-4 story #72): spustí balík pro účetní
 * za měsíc, nebo řekne, že se už připravuje, a u hotového, co v něm chybí. Ven nic nejde, poslání je `send_accountant_pack`.
 * Měsíc určí model, rozsah ověří druh exportu. Krok v deníku a oznámení zapíše hotový export sám. Jen v režimu řemeslník.
 */
final readonly class PrepareAccountantPackTool implements TurnTool
{
    public const string NAME = 'prepare_accountant_pack';

    /** TODO(#746): text pro model bez evalu. */
    private const string DESCRIPTION = 'Připraví podklady pro účetní za jeden měsíc (vystavené doklady a náklady), když je řemeslník chce mít nachystané („udělej mi balík za září“) nebo se ptá, jestli jsou hotové a co v nich chybí. '
        .'Nikomu nic neposílá: když je má dostat účetní, použij rovnou send_accountant_pack. '
        .'Když měsíc neřekl a z rozhovoru neplyne, zeptej se ho. Neříkej, že jsou hotové, dokud to neříká výsledek.';

    /** TODO(#746): text pro model bez evalu. */
    private const string REBUILD = 'True, jen když řemeslník výslovně chce podklady sestavit znovu, třeba proto, že něco přibylo. Jinak vynech.';

    /** TODO(#746): text pro model bez evalu. */
    public const string STARTED = 'Podklady za %s se připravují. Až budou hotové, řemeslníkovi přijde zpráva. Řekni mu, že je připravuješ.';

    /** TODO(#746): text pro model bez evalu. */
    public const string RUNNING = 'Podklady za %s se už připravují, podruhé se nespustily. Až budou hotové, řemeslníkovi přijde zpráva. Řekni mu, že je už chystáš.';

    /** Balík v aplikaci zatím stáhnout nejde, karta v Šuplíku zná jen všechna data. TODO(#746): text pro model bez evalu. */
    public const string READY = 'Podklady za %s jsou připravené. V aplikaci si je řemeslník zatím otevřít ani stáhnout nemůže, tak mu to neslibuj; můžeš mu nabídnout, že je pošleš účetní.';

    /** Čekající poslání starších podkladů padlo. TODO(#746): text pro model bez evalu. */
    public const string REPLACED = 'Starší podklady, které čekaly na jeho souhlas s posláním, už účetní neodejdou; až budou nové hotové, může ti říct, ať je pošleš.';

    /** TODO(#746): text pro model bez evalu. */
    public const string NOT_PREPARED = 'Podklady se nepřipravují: ';

    public function __construct(private MonthPack $packs) {}

    public function name(): string
    {
        return self::NAME;
    }

    public function definition(): Tool
    {
        return new Tool(self::NAME, self::DESCRIPTION, json_encode([
            'type' => 'object',
            'properties' => [
                'month' => ['type' => 'string', 'pattern' => '^\d{4}-\d{2}$', 'description' => MonthPack::MONTH],
                'rebuild' => ['type' => 'boolean', 'description' => self::REBUILD],
            ],
            'required' => ['month'],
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
        $month = MonthPack::month($call);
        if ($month === null) {
            return ToolOutcome::error(self::NOT_PREPARED.MonthPack::INVALID_MONTH);
        }
        $ready = ($call->input['rebuild'] ?? false) === true ? null : self::ready($run, $month);
        if ($ready !== null) {
            return new ToolOutcome($ready);
        }
        $replaced = CompanyContext::run($run->turn->companyId, fn (): array => MonthPack::waitingCards($run, self::newest($month)));
        $started = $this->packs->start($run, $month, $replaced);
        if ($started instanceof ToolOutcome) {
            return $started;
        }
        if (! $started->ok()) {
            return ToolOutcome::fromAction($started, self::NOT_PREPARED.$started->reason);
        }
        // Balík mohl mezitím doběhnout: souběžný, nebo spuštěný tímhle voláním před pádem tahu.
        $text = self::ready($run, $month) ?? sprintf($started->data['started'] === true ? self::STARTED : self::RUNNING, PackClaim::spoken($month));

        return ToolOutcome::fromAction($started, implode(' ', [$text, ...($replaced === [] ? [] : [self::REPLACED])]));
    }

    /** Co říct o hotovém balíku měsíce; `null`, když není, vypršel, nebo je z doby před koncem měsíce, který už skončil. */
    private static function ready(ToolRun $run, LocalDate $month): ?string
    {
        return CompanyContext::run($run->turn->companyId, function () use ($month): ?string {
            $pack = self::newest($month);

            return $pack?->downloadable() === true && ! PackClaim::outdated($pack)
                ? implode(' ', [sprintf(self::READY, PackClaim::spoken($month)), ...MonthPack::facts($pack, monthEnd: true)])
                : null;
        });
    }

    private static function newest(LocalDate $month): ?CompanyExport
    {
        return CompanyExport::newest(ExportKinds::ACCOUNTANT, (string) $month->firstOfMonth());
    }
}
