<?php

namespace App\Domain\CustomerPortal\Steps;

use App\Support\Time\TimeRange;

/**
 * Co krok dostane z formuláře: ID předmětu kroku (termín, nabídka), klíč idempotence ({@see self::actionKey()}), verzi
 * předmětu z vykreslené stránky, vybraný čas (`null` = formulář čas nenese), text zákazníka (`null` = formulář text nenese;
 * platný text zprávy ověří controller) a jednorázový kód (`null` = formulář kód nenese). Předmět je UUID; co je zač,
 * ví jen krok.
 */
final readonly class PortalStepInput
{
    public function __construct(
        public string $subject,
        public string $key,
        public int $version,
        public ?TimeRange $during,
        public ?string $text = null,
        public ?string $code = null,
    ) {}

    /** Klíč idempotence kroku z klíče formuláře, který stránka vykreslila do skrytého pole. */
    public static function actionKey(string $formKey): string
    {
        return 'portal:'.$formKey;
    }
}
