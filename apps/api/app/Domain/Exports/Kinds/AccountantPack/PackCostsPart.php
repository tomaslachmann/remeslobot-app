<?php

namespace App\Domain\Exports\Kinds\AccountantPack;

use App\Domain\Actions\Actor;
use App\Domain\Company\Company;
use App\Domain\Costs\Cost;
use App\Domain\Costs\Text\CostText;
use App\Domain\Exports\Archive\ExportArchive;
use App\Domain\Exports\Parts\Documents\DocumentsPart;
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
 * datem nákupu patří do měsíce, kdy byl zapsaný (den v pásmu firmy), a datum má prázdné, jinak by nebyl v žádném balíku.
 */
final readonly class PackCostsPart implements ExportPart
{
    public const string TABLE = 'naklady.csv';

    private const string FOLDER = 'uctenky';

    private const array HEADER = ['Datum', 'Dodavatel', 'Popis', 'Částka', 'Měna', 'Zakázka', 'Doklad'];

    private const string WITHOUT_RECEIPT = 'bez dokladu';

    private const string PHOTO_UNREADABLE = 'fotku nejde přiložit';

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
     * Nezrušené náklady měsíce `$month`. Volá se v kontextu firmy.
     *
     * @return Builder<Cost>
     */
    public static function costs(LocalDate $month): Builder
    {
        $next = AccountantPack::next($month);
        $recorded = Company::current()->timezone->days($month, $next->previous());

        return Cost::query()->whereNull('cancelled_at')->where(fn (Builder $wanted) => $wanted
            ->where(fn (Builder $dated) => $dated->where('purchased_on', '>=', (string) $month)->where('purchased_on', '<', (string) $next))
            ->orWhere(fn (Builder $undated) => $undated->whereNull('purchased_on')->where('created_at', '>=', $recorded->start)->where('created_at', '<', $recorded->end)));
    }

    public function write(Actor $system, ExportArchive $archive): void
    {
        $company = $system->companyId ?? throw new LogicException('Export patří firmě.');
        /** @var list<Cost> $costs */
        $costs = CompanyContext::run($company, fn (): array => array_values(self::costs($this->month)->with('job:id,title')
            ->orderBy('purchased_on')->orderBy('created_at')->orderBy('id')->get()->all()));

        $rows = [];
        $photos = 0;
        foreach ($costs as $cost) {
            $receipt = $cost->file_id === null ? self::WITHOUT_RECEIPT : $this->addPhoto($system, $company, $archive, $cost->file_id, sprintf('%s/%03d', self::FOLDER, ++$photos));
            $rows[] = [
                CsvFile::date($cost->purchased_on),
                CsvFile::text($cost->supplier),
                CsvFile::text(CostText::description($cost)),
                CsvFile::money($cost->total),
                CsvFile::text($cost->currency),
                // Nejasná zakázka účtenky není režie.
                in_array('job', $cost->unclear_fields, true) ? '' : CsvFile::text(CostText::allocation($cost)),
                $receipt,
            ];
        }
        $archive->addText(self::TABLE, CsvFile::of(self::HEADER, $rows));
    }

    /** Přidá fotku jako `$path` s příponou podle typu a vrátí, co o ní řekne tabulka. */
    private function addPhoto(Actor $system, string $company, ExportArchive $archive, string $fileId, string $path): string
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
        $stream = DocumentsPart::attempt(fn () => $this->files->read($system, $fileId, $type, $subject));
        if ($stream === null) {
            $archive->missing($name, self::PHOTO_MISSING);

            return self::PHOTO_UNREADABLE;
        }
        try {
            $archive->addStream($name, $stream);
        } finally {
            fclose($stream);
        }

        return $name;
    }
}
