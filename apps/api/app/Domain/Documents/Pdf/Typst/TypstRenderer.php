<?php

namespace App\Domain\Documents\Pdf\Typst;

use App\Domain\Documents\Pdf\PdfRenderer;
use App\Domain\Documents\Pdf\PdfSource;
use App\Domain\Documents\Pdf\RenderFailed;
use Illuminate\Filesystem\Filesystem;
use Illuminate\Support\Facades\Config;
use Illuminate\Support\Str;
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
 */
final class TypstRenderer implements PdfRenderer
{
    public function __construct(private readonly Filesystem $files) {}

    public function name(): string
    {
        return 'typst';
    }

    public function render(PdfSource $source): string
    {
        $root = sys_get_temp_dir().'/typst-'.Str::uuid()->toString();
        if (! mkdir($root, 0700) || ! $this->files->copyDirectory($source->template, $root) || ! mkdir($root.'/attachments', 0700)) {
            throw new LogicException('Dočasný kořen renderu PDF nejde připravit.');
        }
        try {
            $this->files->put($root.'/data.json', json_encode($source->data, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE));
            foreach ($source->attachments as $name => $contents) {
                $this->files->put($root.'/attachments/'.$name, $contents);
            }

            return $this->compile($root, $source);
        } finally {
            $this->files->deleteDirectory($root);
        }
    }

    private function compile(string $root, PdfSource $source): string
    {
        $timeout = Config::integer('documents.pdf.typst.timeout');
        $process = new Process([
            Config::string('documents.pdf.typst.binary'), 'compile',
            '--root', $root,
            '--font-path', Config::string('documents.pdf.typst.fonts'),
            '--ignore-system-fonts', '--ignore-embedded-fonts',
            '--pdf-standard', 'a-3b',
            '--creation-timestamp', (string) $source->createdAt->getTimestamp(),
            '--diagnostic-format', 'short',
            'main.typ', 'document.pdf',
        ], $root, timeout: $timeout);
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
}
