<?php

namespace App\Domain\Files\Content;

use App\Domain\Files\FileRejected;
use finfo;
use LogicException;
use RuntimeException;

/** Potvrzený výčet a limity (#146); velikosti MB zde znamenají milion bajtů. */
final class ContentPolicy
{
    /** Největší obrázek (fotka z telefonu); limity PHP v obrazu API ho musí pustit (Dockerfile, #504). */
    public const int IMAGE_LIMIT = 20_000_000;

    private const array LIMITS = [
        'jpeg' => self::IMAGE_LIMIT, 'png' => self::IMAGE_LIMIT, 'heic' => self::IMAGE_LIMIT,
        'webp' => self::IMAGE_LIMIT, 'pdf' => 20_000_000, 'isdoc' => 5_000_000,
        'mpeg_four_audio' => 100_000_000, 'aac' => 100_000_000, 'mpeg_audio' => 100_000_000,
        'ogg_opus' => 100_000_000, 'wav' => 100_000_000,
        'mpeg_four_video' => 200_000_000, 'mov' => 200_000_000,
    ];

    /** Typ média, na který volající může nahrávání omezit, a jak se jmenuje v odmítnutí. */
    public const array MEDIA_TYPE_NAMES = ['image' => 'obrázek'];

    public function __construct(private ContentFormats $formats) {}

    /** Největší povolená velikost nahrávaného souboru v bajtech; kontrola virů ji musí pokrýt (#160). */
    public static function largestUpload(): int
    {
        return max(self::LIMITS);
    }

    /** @return list<string> */
    public static function supportedFormats(): array
    {
        return array_keys(self::LIMITS);
    }

    /**
     * @param  resource  $input
     * @param  string|null  $mediaType  přijmout jen formáty tohoto typu média (`image` pro `image/*`, #504);
     *                                  `null` = všechny povolené
     *
     * @throws FileRejected
     */
    public function prepare(mixed $input, ?string $mediaType = null): PreparedContent
    {
        if ($mediaType !== null && ! array_key_exists($mediaType, self::MEDIA_TYPE_NAMES)) {
            throw new LogicException("Neznámý typ média {$mediaType}.");
        }
        if (! is_resource($input) || get_resource_type($input) !== 'stream') {
            throw new FileRejected(FileRejected::INVALID_CONTENT, 'Soubor musí být stream.');
        }
        $output = fopen('php://temp/maxmemory:2097152', 'w+b');
        if ($output === false) {
            throw new RuntimeException('Dočasný stream nelze vytvořit.');
        }
        try {
            $header = fread($input, 8192);
            if ($header === false || $header === '') {
                throw new FileRejected(FileRejected::INVALID_CONTENT, 'Soubor je prázdný nebo nečitelný.');
            }
            $magic = (new finfo(FILEINFO_MIME_TYPE))->buffer($header);
            $format = null;
            foreach ($this->formats->all() as $candidate) {
                if ($candidate->detect($header, is_string($magic) ? $magic : null)) {
                    $format = $candidate;
                    break;
                }
            }
            if ($format === null) {
                throw new FileRejected(FileRejected::INVALID_CONTENT, 'Typ souboru není povolený.');
            }
            if ($mediaType !== null && ! str_starts_with($format->mime(), $mediaType.'/')) {
                throw new FileRejected(FileRejected::TYPE_NOT_ACCEPTED, 'Sem jde poslat jen '.self::MEDIA_TYPE_NAMES[$mediaType].'.');
            }
            $limit = self::LIMITS[$format->name()] ?? throw new LogicException('Chybí limit registrovaného formátu.');
            $hash = hash_init('sha256');
            $size = 0;
            do {
                $size += strlen($header);
                if ($size > $limit) {
                    throw FileRejected::tooLarge();
                }
                hash_update($hash, $header);
                if (fwrite($output, $header) !== strlen($header)) {
                    throw new RuntimeException('Dočasný stream nelze zapsat.');
                }
                $header = fread($input, 8192);
                if ($header === false || ($header === '' && ! feof($input))) {
                    throw new RuntimeException('Soubor nelze přečíst.');
                }
            } while ($header !== '');
            rewind($output);
            $format->validate($output);
            rewind($output);

            return new PreparedContent($output, hash_final($hash), $format->mime(), $size);
        } catch (\Throwable $e) {
            fclose($output);
            throw $e;
        }
    }
}
