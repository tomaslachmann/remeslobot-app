<?php

namespace App\Domain\Exports\Kinds\AccountantPack;

use App\Domain\Actions\Actor;
use App\Domain\Company\Company;
use App\Domain\Costs\Cost;
use App\Domain\Costs\Text\CostText;
use App\Domain\Exports\Archive\ExportArchive;
use App\Domain\Exports\Messages\PackGaps;
use App\Domain\Exports\Parts\ExportPart;
use App\Domain\Files\Files;
use App\Support\Tenancy\CompanyContext;
use App\Support\Time\LocalDate;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Query\JoinClause;
use Illuminate\Support\Facades\DB;
use LogicException;
use Symfony\Component\Mime\MimeTypes;

/**
 * Náklady balíku podle data nákupu (rozhodnutí 23. 11. 2026, #505: „Ano, tabulka a fotky“): tabulka a fotky účtenek.
 * Řádek říká jméno souboru své fotky, nebo „bez dokladu“. Zrušený náklad (#1544) v balíku není. Náklad s nejasným
 * datem nákupu patří do měsíce, kdy byl zapsaný (den v pásmu firmy,
 * rozhodnutí 22. 12. 2026: „Podle dne zápisu“); v poznámce má „chybí datum“. Účtenka zapsaná až po odeslaném balíku svého měsíce
 * jde do dalšího jako doplněk (rozhodnutí 22. 12. 2026: „Ano, doplněk“).
 */
final readonly class PackCostsPart implements ExportPart
{
    public const string TABLE = 'naklady.csv';

    /** Druh záznamu v obsahu exportu. */
    private const string ITEM = 'cost';

    /** Den, podle kterého náklad patří do měsíce; parametr je pásmo firmy. */
    private const string DAY = 'coalesce(costs.purchased_on, (costs.created_at at time zone ?::text)::date)';

    private const string FOLDER = 'uctenky';

    private const string SUPPLEMENT_FOLDER = 'doplnek/uctenky';

    private const array HEADER = ['Datum', 'Dodavatel', 'Popis', 'Částka', 'Měna', 'Zakázka', 'Doklad', 'Doplněk za měsíc', 'Poznámka'];

    private const string WITHOUT_RECEIPT = 'bez dokladu';

    private const string PHOTO_MISSING = 'Fotka se ještě kontroluje, nebo ji nejde přečíst.';

    /** @param  LocalDate  $month  první den měsíce balíku */
    public function __construct(private Files $files, private LocalDate $month) {}

    public function name(): string
    {
        return 'accountant_costs';
    }

    public function title(): string
    {
        return 'Náklady';
    }

    /**
     * Nezrušené náklady balíku za měsíc `$month` podle data nákupu, s nejasným datem podle dne zápisu v pásmu firmy,
     * i s doplňky ({@see PackItems}). Volá se v kontextu firmy.
     *
     * @return Builder<Cost>
     */
    public static function costs(LocalDate $month): Builder
    {
        return PackItems::of(self::records(), $month, self::ITEM, self::DAY, [Company::current()->timezone->name]);
    }

    /** @return list<string> starší měsíce s nákladem, které účetní neodešly ({@see PackItems::unsentMonths()}) */
    public static function unsentMonths(LocalDate $month): array
    {
        return PackItems::unsentMonths(self::records(), $month, self::DAY, [Company::current()->timezone->name]);
    }

    /** @return Builder<Cost> */
    private static function records(): Builder
    {
        return Cost::query()->whereNull('cancelled_at');
    }

    public function write(Actor $system, ExportArchive $archive): void
    {
        $company = $system->companyId ?? throw new LogicException('Export patří firmě.');
        [$costs, $timezone] = CompanyContext::run($company, fn (): array => [array_values(self::costs($this->month)->with('job:id,title')
            ->orderBy('purchased_on')->orderBy('created_at')->orderBy('id')->get()->all()), Company::current()->timezone]);

        $rows = [];
        $carried = [];
        $photos = 0;
        foreach ($costs as $cost) {
            $day = $cost->purchased_on === null ? $timezone->localDate($cost->created_at) : LocalDate::fromString($cost->purchased_on);
            $supplementFor = PackItems::supplementFor($day, $this->month);
            $folder = $supplementFor === null ? self::FOLDER : self::SUPPLEMENT_FOLDER;
            $photo = $cost->file_id === null ? null : $this->addPhoto($system, $company, $archive, $cost->file_id, sprintf('%s/%03d', $folder, ++$photos));
            $missing = array_keys(array_filter([PackGaps::DATE => $cost->purchased_on === null, 'fotka' => $cost->file_id !== null && $photo === null]));
            $rows[] = [
                CsvFile::date($cost->purchased_on),
                CsvFile::text($cost->supplier),
                CsvFile::text(CostText::description($cost)),
                CsvFile::money($cost->total),
                CsvFile::text($cost->currency),
                // Nejasná zakázka účtenky není režie.
                in_array('job', $cost->unclear_fields, true) ? '' : CsvFile::text(CostText::allocation($cost)),
                $cost->file_id === null ? self::WITHOUT_RECEIPT : $photo ?? '',
                $supplementFor ?? '',
                PackItems::note($missing),
            ];
            $carried[$cost->id] = $missing;
        }
        $archive->addText(self::TABLE, CsvFile::of(self::HEADER, $rows));
        // Až s tabulkou: náklady části, která selhala, zabalené nejsou.
        foreach ($carried as $id => $missing) {
            $archive->carries(self::ITEM, $id, $missing);
        }
    }

    /** Přidá fotku jako `$path` s příponou podle typu a vrátí její jméno, nebo `null`, když ji přečíst nejde. */
    private function addPhoto(Actor $system, string $company, ExportArchive $archive, string $fileId, string $path): ?string
    {
        $file = CompanyContext::run($company, fn () => DB::table('files')->join('file_objects', function (JoinClause $join): void {
            $join->on('files.object_id', '=', 'file_objects.id')->on('files.company_id', '=', 'file_objects.company_id');
        })->where('files.id', $fileId)->first(['files.subject_type', 'files.subject_id', 'file_objects.mime']));
        $type = $file?->subject_type;
        $subject = $file?->subject_id;
        $mime = $file?->mime;
        if (! is_string($type) || ! is_string($subject) || ! is_string($mime)) {
            throw new LogicException('Náklad odkazuje na soubor, který firma nemá.');
        }
        $name = $path.'.'.(MimeTypes::getDefault()->getExtensions($mime)[0] ?? 'bin');
        $stream = ExportArchive::attempt(fn () => $this->files->read($system, $fileId, $type, $subject));
        if ($stream === null) {
            $archive->missing($name, self::PHOTO_MISSING);

            return null;
        }
        try {
            $archive->addStream($name, $stream);
        } finally {
            fclose($stream);
        }

        return $name;
    }
}
