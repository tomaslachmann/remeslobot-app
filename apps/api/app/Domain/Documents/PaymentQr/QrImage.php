<?php

namespace App\Domain\Documents\PaymentQr;

use chillerlan\QRCode\Common\EccLevel;
use chillerlan\QRCode\Output\QRGdImagePNG;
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
 *
 * E-mail (#1595) dostane tentýž kód jako PNG ({@see self::png()}): poštovní klienti SVG v těle zprávy neukazují.
 */
final class QrImage
{
    /** Velikost modulu PNG v bodech: kód zůstane čitelný i zmenšený v těle e-mailu. */
    private const int PNG_SCALE = 8;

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

    /** PNG téhož kódu (rozšíření GD): černé moduly na bílé, {@see self::PNG_SCALE} bodů na modul, stejná oprava chyb a tichá zóna. */
    public static function png(string $spayd): string
    {
        $options = new QROptions([
            'outputInterface' => QRGdImagePNG::class,
            'outputBase64' => false,
            'eccLevel' => EccLevel::M,
            'addQuietzone' => true,
            'quietzoneSize' => 4,
            'scale' => self::PNG_SCALE,
            'imageTransparent' => false,
        ]);

        $png = (new QRCode($options))->render($spayd);

        return is_string($png) ? $png : throw new LogicException('Knihovna QR nevrátila PNG jako bajty.');
    }
}
