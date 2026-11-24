<?php

namespace Tests\Support\Pdf;

use chillerlan\QRCode\Common\LuminanceSourceAbstract;
use chillerlan\QRCode\Decoder\QRCodeDecoderException;
use chillerlan\QRCode\QROptions;
use chillerlan\Settings\SettingsContainerInterface;

/**
 * Šedý obrázek PGM (P5, 8 bitů; výstup `pdftoppm -gray`) pro čtečku QR z chillerlan/php-qrcode. Obraz API nemá
 * GD ani Imagick, se kterými knihovna čte jinak; QR v PDF dokladu (#1450) se tak čte z rasteru strany.
 */
final class PgmLuminanceSource extends LuminanceSourceAbstract
{
    public function __construct(string $pgm, SettingsContainerInterface|QROptions $options = new QROptions)
    {
        if (preg_match('/\AP5\s+(\d+)\s+(\d+)\s+255\s/', $pgm, $header) !== 1) {
            throw new QRCodeDecoderException('Obrázek není 8bitové PGM (P5).');
        }
        parent::__construct((int) $header[1], (int) $header[2], $options);
        $pixels = substr($pgm, strlen($header[0]));
        if (strlen($pixels) !== $this->width * $this->height) {
            throw new QRCodeDecoderException('PGM nemá data ke všem pixelům.');
        }
        $this->luminances = array_values(unpack('C*', $pixels) ?: []);
    }

    public static function fromFile(string $path, SettingsContainerInterface|QROptions $options = new QROptions): static
    {
        return new self((string) file_get_contents(self::checkFile($path)), $options);
    }

    public static function fromBlob(string $blob, SettingsContainerInterface|QROptions $options = new QROptions): static
    {
        return new self($blob, $options);
    }
}
