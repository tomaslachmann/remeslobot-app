<?php

namespace Tests\Support\Pdf;

use App\Domain\Documents\PaymentQr\QrImage;
use App\Domain\Documents\Pdf\PdfRenderers;
use App\Domain\Documents\Pdf\PdfSource;
use DateTimeImmutable;

/**
 * Šablona dokladu `resources/typst/document` nad syntetickými daty (#1450): tvar `PrintedDocument` z golden tisku
 * (#1449) s vlastními položkami a poli, vyrenderovaný skutečným Typstem.
 */
final class DocumentTemplate
{
    public const string SPAYD = 'SPD*1.0*ACC:CZ6508000000192000145399*AM:6456.50*CC:CZK*DT:20261119*MSG:2026000001*X-VS:2026000001';

    /** @return array<string, mixed> */
    public static function golden(string $fixture): array
    {
        $golden = json_decode((string) file_get_contents(base_path('tests/Fixtures/Printing/printed-documents.json')), true, flags: JSON_THROW_ON_ERROR);

        return $golden[$fixture];
    }

    /** @return array<string, string> */
    public static function line(int $i, ?string $name = null): array
    {
        return [
            'name' => $name ?? sprintf('Položka %03d pokládka podlahy', $i), 'quantity' => '18,5', 'unit' => 'm²', 'unit_price' => '349',
            'unit_price_net' => '349', 'vat_rate' => '21 %', 'amount' => '6 456,50', 'base' => '6 456,50', 'vat' => '1 355,87', 'total' => '7 812,37',
        ];
    }

    /** @return list<array<string, string>> */
    public static function lines(int $count): array
    {
        return array_map(fn (int $i) => self::line($i), range(1, $count));
    }

    /**
     * PDF golden fixture `$fixture` s položkami `$lines`; `$data` přepíše celé klíče dat. Hotovost je bez QR.
     *
     * @param  list<array<string, string>>  $lines
     * @param  array<string, mixed>  $data
     */
    public static function render(string $fixture, array $lines, array $data = []): string
    {
        return app(PdfRenderers::class)->get('typst')->render(new PdfSource(
            resource_path('typst/document'),
            [...self::golden($fixture), 'lines' => $lines, 'qr' => $fixture === 'cash' ? null : QrImage::svg(self::SPAYD), 'isdoc' => 'doklad.isdoc', ...$data],
            ['doklad.isdoc' => '<Invoice/>'],
            new DateTimeImmutable('@1762333200'),
        ));
    }

    /**
     * Strany PDF jako text bez rozdílu mezer.
     *
     * @return list<string>
     */
    public static function pageTexts(string $pdf): array
    {
        return array_map(fn (int $page) => Poppler::flat(Poppler::text($pdf, $page)), range(1, Poppler::pages($pdf)));
    }

    /**
     * Slova PDF pod spodním okrajem tiskové plochy (A4 842 bodů, okraj 64), kromě patičky „Strana X z Y“, která v okraji leží.
     *
     * @return list<array{text: string, xMin: float, yMin: float, xMax: float, yMax: float}>
     */
    public static function belowPrintArea(string $pdf): array
    {
        return collect(range(1, Poppler::pages($pdf)))->flatMap(function (int $page) use ($pdf) {
            $words = Poppler::words($pdf, $page);
            $footer = collect($words)->firstWhere('text', 'Strana')['yMin'] ?? 0;

            return array_filter($words, fn (array $word) => abs($word['yMin'] - $footer) > 2 && $word['yMax'] > 842 - 64);
        })->values()->all();
    }
}
