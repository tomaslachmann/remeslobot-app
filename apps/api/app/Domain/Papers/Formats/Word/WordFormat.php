<?php

namespace App\Domain\Papers\Formats\Word;

use App\Domain\Documents\Pdf\DirectoryDigest;
use App\Domain\Documents\Pdf\PdfSource;
use App\Domain\Documents\Pdf\RenderFailed;
use App\Domain\Files\Reading\ReaderProcess;
use App\Domain\Papers\Formats\PaperFormat;
use finfo;
use Illuminate\Filesystem\Filesystem;
use Illuminate\Support\HtmlString;
use Illuminate\Support\Str;
use LogicException;
use ZipArchive;

/**
 * Word dokumentu (#2287): data tisku vypíšou šablony `resources/views/papers/word` jako HTML a pandoc z něj udělá `.docx`.
 * Jak vypadá který druh bloku, ví šablona `blocks/<druh>.blade.php`; tady se podle druhu nic nevětví.
 *
 * Všechen text šablony escapují, takže z dokumentu nevznikne značka ani odkaz na soubor. Druhá pojistka je `--sandbox`:
 * pandoc nepřečte jiný soubor než vstup, fotky proto dostane přímo v něm (`data:`). Prázdné prostředí, čas a paměť drží
 * {@see ReaderProcess}. Místo na podpis Word nemá, podepisuje se PDF (#2289).
 */
final readonly class WordFormat implements PaperFormat
{
    public const string NAME = 'docx';

    /** Větší Word modul souborů neuloží (`ContentPolicy`). Fotky Word nezmenší, moc velké se poznají už před převodem. */
    private const int MAX_BYTES = 20_000_000;

    /** Soubor s vlastnostmi v balíku Wordu. */
    private const string PROPERTIES = 'docProps/core.xml';

    public function __construct(private Filesystem $files) {}

    public function name(): string
    {
        return self::NAME;
    }

    public function render(PdfSource $source): array
    {
        if (array_sum(array_map(strlen(...), $source->attachments)) > self::MAX_BYTES) {
            throw new RenderFailed('Fotky dokumentu jsou pro Word moc velké, dohromady víc než 20 MB.');
        }
        $root = sys_get_temp_dir().'/word-'.Str::uuid()->toString();
        if (! mkdir($root, 0700)) {
            throw new LogicException('Dočasná složka pro Word nejde založit.');
        }
        try {
            $this->write($root.'/paper.html', view('papers.word.document', [...$source->data, 'text' => self::text(...)])->render(), $source->attachments);

            return [$this->convert($root, $source->createdAt->getTimestamp()), DirectoryDigest::of(resource_path('views/papers/word')), self::version()];
        } finally {
            $this->files->deleteDirectory($root);
        }
    }

    /**
     * HTML s obsahem fotek místo jejich jmen. Zapisuje se po částech, ať v paměti není každá fotka několikrát. `src="` se
     * v textu dokumentu objevit nemůže, uvozovky má escapované.
     *
     * @param  array<string, string>  $photos  obsah podle jména
     *
     * @throws RenderFailed zápis se nepovedl; Word bez fotky nebo části textu nesmí vzniknout
     */
    private function write(string $path, string $html, array $photos): void
    {
        $parts = explode(' src="', $html);
        $this->append($path, array_shift($parts));
        foreach ($parts as $part) {
            [$name, $rest] = explode('"', $part, 2);
            $this->append($path, ' src="data:'.(new finfo(FILEINFO_MIME_TYPE))->buffer($photos[$name]).';base64,');
            $this->append($path, base64_encode($photos[$name]));
            $this->append($path, '"'.$rest);
        }
    }

    private function append(string $path, string $contents): void
    {
        if ($this->files->append($path, $contents) !== strlen($contents)) {
            throw new RenderFailed('Podklad pro Word nejde zapsat na disk.');
        }
    }

    private function convert(string $root, int $createdAt): string
    {
        $output = $root.'/paper.docx';
        $done = ReaderProcess::output([
            'pandoc', '+RTS', '-M'.ReaderProcess::MEMORY_BYTES, '-RTS', '--quiet', '--sandbox',
            '--from', 'html', '--to', 'docx', '--output', $output, $root.'/paper.html',
        ], ReaderProcess::PANDOC_ADDRESS_SPACE);
        if ($done === null || ! is_file($output)) {
            throw new RenderFailed('Pandoc Word nevytvořil, nebo to nestihl v limitu.');
        }
        if ($this->files->size($output) > self::MAX_BYTES) {
            throw new RenderFailed('Word dokumentu je větší než 20 MB.');
        }

        self::stamp($output, $createdAt);

        return $this->files->get($output);
    }

    /** Čas vzniku ve vlastnostech Wordu: se `--sandbox` pandoc čas nezná a píše začátek roku 1970, vždy stejně. */
    private static function stamp(string $path, int $createdAt): void
    {
        $zip = new ZipArchive;
        $opened = $zip->open($path) === true;
        $properties = $opened ? $zip->getFromName(self::PROPERTIES) : false;
        if ($properties === false
            || ! $zip->addFromString(self::PROPERTIES, str_replace('1970-01-01T00:00:00Z', gmdate('Y-m-d\TH:i:s\Z', $createdAt), $properties))
            || ! $zip->setMtimeName(self::PROPERTIES, $createdAt) || ! $zip->close()) {
            throw new RenderFailed('Vlastnosti Wordu nejde zapsat.');
        }
    }

    /** „pandoc 3.14“ */
    private static function version(): string
    {
        $version = strtok((string) ReaderProcess::output(['pandoc', '--version'], ReaderProcess::PANDOC_ADDRESS_SPACE), "\n");

        return $version !== false ? trim($version) : throw new RenderFailed('Verze pandocu nejde zjistit.');
    }

    /** Text dokumentu do HTML: escapovaný, s konci řádků. */
    private static function text(string $value): HtmlString
    {
        return new HtmlString(str_replace(["\r\n", "\r", "\n"], '<br>', e($value)));
    }
}
