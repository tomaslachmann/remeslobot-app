<?php

namespace Tests\Support\CustomerPortal;

use DOMDocument;
use DOMElement;
use DOMXPath;

/** Formuláře stránky portálu tak, jak je stránka vykreslila: testy je odesílají jako zákazník v prohlížeči. */
final class PortalForms
{
    /**
     * Skrytá pole `$index`-tého formuláře kroku `$step` (pole podle XPath `$select`, výchozí jen `input`); `null`, když ho stránka nemá.
     *
     * @return array<string, string>|null
     */
    public static function find(mixed $test, string $token, string $step, int $index = 0, string $select = './/input'): ?array
    {
        $html = new DOMDocument;
        @$html->loadHTML('<?xml encoding="utf-8"?>'.$test->get("/p/{$token}")->assertOk()->content());
        $xpath = new DOMXPath($html);
        $form = $xpath->query("//form[input[@name='step'][@value='{$step}']]")->item($index);
        if ($form === null) {
            return null;
        }
        $fields = [];
        foreach ($xpath->query($select, $form) ?: [] as $input) {
            if ($input instanceof DOMElement) {
                $fields[$input->getAttribute('name')] = $input->getAttribute('value');
            }
        }

        return $fields;
    }
}
