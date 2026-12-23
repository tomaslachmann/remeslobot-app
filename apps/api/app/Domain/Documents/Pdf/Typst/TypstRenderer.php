<?php

namespace App\Domain\Documents\Pdf\Typst;

use App\Domain\Documents\Pdf\DirectoryDigest;
use App\Domain\Documents\Pdf\PdfRenderer;
use App\Domain\Documents\Pdf\PdfSource;
use App\Domain\Documents\Pdf\RenderFailed;
use Illuminate\Filesystem\Filesystem;
use Illuminate\Support\Facades\Config;
use Illuminate\Support\Str;
use JsonException;
use LogicException;
use Symfony\Component\Process\Exception\ProcessTimedOutException;
use Symfony\Component\Process\Process;

/**
 * Typst CLI z obrazu (#1448, Typst 0.15.1 v `apps/api/Dockerfile`). Každý render dostane vlastní
 * dočasný kořen (`--root`), takže šablona nepřečte nic mimo svůj zdroj, a po renderu se smaže.
 *
 * Výstup je PDF/A-3b, které unese vložený ISDOC. Písma jsou jen z repa (`documents.pdf.typst.fonts`):
 * systémová ani vestavěná v Typstu se nepoužijí, takže vzhled ani bajty nezávisí na stroji. Čas
 * vzniku jde z {@see PdfSource::$createdAt} (`--creation-timestamp`); bez něj by Typst vzal
 * aktuální čas a stejný doklad by dal pokaždé jiné PDF.
 *
 * Znaky, které písma mají, dostane šablona v `characters.txt` ({@see FontCoverage}); ostatní v textu dat nahradí
 * `document/parts/printable.typ`, protože by kvůli nim PDF nevzniklo.
 */
final class TypstRenderer implements PdfRenderer
{
    /** Verze rendereru ({@see self::version()}), zjištěná jednou za proces. */
    private ?string $version = null;

    public function __construct(private readonly Filesystem $files) {}

    public function name(): string
    {
        return 'typst';
    }

    public function render(PdfSource $source): string
    {
        $root = sys_get_temp_dir().'/typst-'.Str::uuid()->toString();
        if (! mkdir($root, 0700)) {
            throw new LogicException('Dočasný kořen renderu PDF nejde založit.');
        }
        try {
            if (! $this->files->copyDirectory($source->template, $root) || ! mkdir($root.'/attachments', 0700)) {
                throw new LogicException('Dočasný kořen renderu PDF nejde připravit.');
            }
            try {
                $data = json_encode($source->data, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE);
            } catch (JsonException) {
                throw new RenderFailed('Data PDF nejdou zapsat jako JSON.');
            }
            $this->files->put($root.'/data.json', $data);
            $this->files->put($root.'/characters.txt', FontCoverage::characterClass(Config::string('documents.pdf.typst.fonts')));
            foreach ($source->attachments as $name => $contents) {
                $this->files->put($root.'/attachments/'.$name, $contents);
            }

            return $this->compile($root, $source);
        } finally {
            $this->files->deleteDirectory($root);
        }
    }

    /**
     * „typst 0.15.1 (…) fonts:<otisk>“: verze binárky, kterou render volá, a otisk písem z repa
     * ({@see DirectoryDigest}). Písma předává renderer, ne šablona, takže jejich změna mění verzi rendereru.
     */
    public function version(): string
    {
        if ($this->version === null) {
            $process = new Process([Config::string('documents.pdf.typst.binary'), '--version'], null, self::environment(), timeout: 10);
            try {
                $process->run();
            } catch (ProcessTimedOutException) {
                throw new RenderFailed('Verze Typstu nejde zjistit.');
            }
            $version = trim($process->getOutput());
            $version = $process->isSuccessful() && $version !== '' ? $version : throw new RenderFailed('Verze Typstu nejde zjistit.');
            $this->version = $version.' fonts:'.DirectoryDigest::of(Config::string('documents.pdf.typst.fonts'));
        }

        return $this->version;
    }

    private function compile(string $root, PdfSource $source): string
    {
        // Nula by pro Symfony Process znamenala render bez meze; zaseknutý Typst by držel worker navždy.
        $timeout = Config::integer('documents.pdf.typst.timeout');
        if ($timeout < 1) {
            throw new LogicException('documents.pdf.typst.timeout (TYPST_TIMEOUT) musí být aspoň 1 s.');
        }
        $process = new Process([
            Config::string('documents.pdf.typst.binary'), 'compile',
            '--root', $root,
            '--font-path', Config::string('documents.pdf.typst.fonts'),
            '--ignore-system-fonts', '--ignore-embedded-fonts',
            '--pdf-standard', 'a-3b',
            '--creation-timestamp', (string) $source->createdAt->getTimestamp(),
            '--diagnostic-format', 'short',
            'main.typ', 'document.pdf',
        ], $root, self::environment(), timeout: $timeout);
        try {
            $process->run();
        } catch (ProcessTimedOutException) {
            throw new RenderFailed("Render PDF nedoběhl do {$timeout} s.");
        }
        if (! $process->isSuccessful() || ! is_file($root.'/document.pdf')) {
            throw new RenderFailed("Typst šablonu PDF nevyrenderoval (kód {$process->getExitCode()}).", $process->getErrorOutput());
        }

        return $this->files->get($root.'/document.pdf');
    }

    /**
     * Prostředí procesu: jen `PATH`. Symfony Process jinak předá celé prostředí PHP včetně klíčů z `.env`;
     * hodnota `false` proměnnou z předávaného prostředí vyřadí. Typst nic dalšího nepotřebuje a jeho vlastní
     * proměnné (`TYPST_*`) by obešly pevné příznaky renderu.
     *
     * @return array<string, string|false>
     */
    private static function environment(): array
    {
        $path = getenv('PATH');

        return ['PATH' => is_string($path) && $path !== '' ? $path : '/usr/local/bin:/usr/bin:/bin']
            + array_fill_keys(array_map('strval', array_keys(getenv() + $_ENV)), false);
    }
}
