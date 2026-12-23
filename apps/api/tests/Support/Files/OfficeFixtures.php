<?php

namespace Tests\Support\Files;

use RuntimeException;
use ZipArchive;

/** Word a Excel jako nejmenší platný balík; části jdou přidat nebo přepsat. */
final class OfficeFixtures
{
    public const string DOCX_MAIN = 'application/vnd.openxmlformats-officedocument.wordprocessingml.document.main+xml';

    public const string DOCM_MAIN = 'application/vnd.ms-word.document.macroEnabled.main+xml';

    public const string XLSX_MAIN = 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet.main+xml';

    public const string XLSM_MAIN = 'application/vnd.ms-excel.sheet.macroEnabled.main+xml';

    /** @param  array<string, string>  $parts */
    public static function docx(array $parts = [], string $mainType = self::DOCX_MAIN): string
    {
        return self::zip([
            '[Content_Types].xml' => self::contentTypes(['/word/document.xml' => $mainType]),
            'word/document.xml' => '<w:document xmlns:w="http://schemas.openxmlformats.org/wordprocessingml/2006/main"/>',
            ...$parts,
        ]);
    }

    /** @param  array<string, string>  $parts */
    public static function xlsx(array $parts = [], string $mainType = self::XLSX_MAIN): string
    {
        return self::zip([
            '[Content_Types].xml' => self::contentTypes(['/xl/workbook.xml' => $mainType]),
            'xl/workbook.xml' => '<workbook xmlns="http://schemas.openxmlformats.org/spreadsheetml/2006/main"/>',
            ...$parts,
        ]);
    }

    /** @param  array<string, string>  $types  část => typ */
    public static function contentTypes(array $types, string $prolog = ''): string
    {
        $overrides = implode('', array_map(fn (string $part, string $type): string => "<Override PartName=\"{$part}\" ContentType=\"{$type}\"/>", array_keys($types), $types));

        return '<?xml version="1.0" encoding="UTF-8"?>'.$prolog.'<Types xmlns="http://schemas.openxmlformats.org/package/2006/content-types">'
            .'<Default Extension="xml" ContentType="application/xml"/>'.$overrides.'</Types>';
    }

    /** Tentýž balík s jednou částí pod heslem. */
    public static function encrypted(string $bytes, string $part): string
    {
        $path = tempnam(sys_get_temp_dir(), 'office');
        $zip = new ZipArchive;
        if ($path === false || file_put_contents($path, $bytes) === false || $zip->open($path) !== true) {
            throw new RuntimeException('Neplatná fixture.');
        }
        try {
            if (! $zip->setEncryptionName($part, ZipArchive::EM_AES_256, 'heslo') || ! $zip->close()) {
                throw new RuntimeException('Část nejde zašifrovat.');
            }

            return (string) file_get_contents($path);
        } finally {
            unlink($path);
        }
    }

    /** @param  array<string, string>  $parts */
    public static function zip(array $parts): string
    {
        $path = tempnam(sys_get_temp_dir(), 'office');
        $zip = new ZipArchive;
        if ($path === false || $zip->open($path, ZipArchive::OVERWRITE) !== true) {
            throw new RuntimeException('Neplatná fixture.');
        }
        try {
            foreach ($parts as $name => $content) {
                $zip->addFromString((string) $name, $content);
            }
            $zip->close();

            return (string) file_get_contents($path);
        } finally {
            unlink($path);
        }
    }
}
