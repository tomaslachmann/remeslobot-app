<?php

namespace App\Domain\Documents\PaymentQr;

use chillerlan\QRCode\Common\EccLevel;
use chillerlan\QRCode\Output\QRMarkupSVG;
use chillerlan\QRCode\QRCode;
use chillerlan\QRCode\QROptions;
use LogicException;

/**
 * Obrázek QR Platby pro PDF dokladu (#1450): SVG z řetězce {@see Spayd} (knihovna chillerlan/php-qrcode,
 * MIT/Apache-2.0). Vektor zůstane ostrý při každém zvětšení a nepotřebuje GD ani Imagick.
 *
 * Oprava chyb M (asi 15 %) doporučuje specifikace QR Platby (ČBA); tichá zóna 4 moduly podle normy QR.
 * Stejný řetězec dá vždy stejné SVG, takže PDF zůstane deterministické.
 */
final class QrImage
{
    public static function svg(string $spayd): string
    {
        $options = new QROptions([
            'outputInterface' => QRMarkupSVG::class,
            'outputBase64' => false,
            'svgAddXmlHeader' => false,
            'eccLevel' => EccLevel::M,
            'addQuietzone' => true,
            'quietzoneSize' => 4,
            'drawLightModules' => false,
            'connectPaths' => true,
        ]);

        $svg = (new QRCode($options))->render($spayd);

        return is_string($svg) ? $svg : throw new LogicException('Knihovna QR nevrátila SVG jako text.');
    }
}
