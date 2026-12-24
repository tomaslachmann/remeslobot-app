<?php

namespace App\Domain\Papers\Formats\Word;

use App\Domain\Documents\Pdf\DirectoryDigest;
use App\Domain\Documents\Pdf\PdfSource;
use App\Domain\Documents\Pdf\RenderFailed;
use App\Domain\Files\Reading\ReaderProcess;
use App\Domain\Papers\Formats\PaperFormat;
use Illuminate\Filesystem\Filesystem;
use Illuminate\Support\HtmlString;
use Illuminate\Support\Str;
use LogicException;

/**
 * Word dokumentu (#2287): data tisku vypíšou šablony `resources/views/papers/word` jako HTML a pandoc z něj udělá `.docx`.
 * Jak vypadá který druh bloku, ví šablona `blocks/<druh>.blade.php`; tady se podle druhu nic nevětví.
 *
 * Všechen text šablony escapují, takže z dokumentu nevznikne značka ani odkaz na soubor; na disk ukazují jen jména fotek,
 * která přidělil kód. Pandoc běží bez `--sandbox`: s ním by fotky musely být přímo v HTML (`data:`) a už kolem 20 MB
 * fotek převod neprojde mezí paměti nebo času. Prázdné prostředí, čas a paměť drží {@see ReaderProcess}.
 *
 * Místo na podpis Word nemá, podepisuje se PDF (#2289).
 */
final readonly class WordFormat implements PaperFormat
{
    public const string NAME = 'docx';

    /** Řemeslníkovi v oznámení i při pokusu Word stáhnout. */
    public const string NOTICE = 'Word dokumentu se nepodařilo vytvořit. Dokument je uložený, jen k němu zatím není Word. Řekni mi a zkusím to znovu.';

    /** Větší Word modul souborů neuloží (`ContentPolicy`). Fotky Word nezmenší, moc velké se poznají už před převodem. */
    private const int MAX_BYTES = 20_000_000;

    public function __construct(private Filesystem $files) {}

    public function name(): string
    {
        return self::NAME;
    }

    public function rendersItself(): bool
    {
        return false;
    }

    public function failureText(): string
    {
        return self::NOTICE;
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
            $this->write($root.'/paper.html', view('papers.word.document', [...$source->data, 'text' => self::text(...)])->render());
            foreach ($source->attachments as $name => $contents) {
                $this->write($root.'/'.$name, $contents);
            }

            return [$this->convert($root, $source->createdAt->getTimestamp()), DirectoryDigest::of(resource_path('views/papers/word')), self::version()];
        } finally {
            $this->files->deleteDirectory($root);
        }
    }

    /** @throws RenderFailed zápis se nepovedl; pandoc by chybějící fotku jen vynechal a Word by ji navždy neměl */
    private function write(string $path, string $contents): void
    {
        if ($this->files->put($path, $contents) !== strlen($contents)) {
            throw new RenderFailed('Podklad pro Word nejde zapsat na disk.');
        }
    }

    /** `SOURCE_DATE_EPOCH` je čas vzniku ve vlastnostech Wordu; bez něj by stejný dokument dal pokaždé jiné bajty. */
    private function convert(string $root, int $createdAt): string
    {
        $output = $root.'/paper.docx';
        $done = ReaderProcess::output([
            'env', 'SOURCE_DATE_EPOCH='.$createdAt,
            'pandoc', '+RTS', '-M'.ReaderProcess::MEMORY_BYTES, '-RTS', '--quiet',
            '--from', 'html', '--to', 'docx', '--resource-path', $root, '--output', $output, $root.'/paper.html',
        ], ReaderProcess::PANDOC_ADDRESS_SPACE);
        if ($done === null || ! is_file($output)) {
            throw new RenderFailed('Pandoc Word nevytvořil, nebo to nestihl v limitu.');
        }
        if ($this->files->size($output) > self::MAX_BYTES) {
            throw new RenderFailed('Word dokumentu je větší než 20 MB.');
        }

        return $this->files->get($output);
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
