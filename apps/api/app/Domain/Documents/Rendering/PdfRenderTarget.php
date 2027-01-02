<?php

namespace App\Domain\Documents\Rendering;

use App\Domain\Actions\Action;
use App\Domain\Documents\Pdf\PdfSource;
use App\Domain\Proposals\Actions\RaiseProposal;

/**
 * Co se renderuje do uloženého PDF (#1452, sjednoceno v #1952): vystavený doklad, podepsaný předávací protokol.
 * Společné kroky (render, uložení přes Files s oknem údržby, záznam, selhání po pokusech) jsou jednou
 * ve {@see StoreRenderedPdf} a {@see RenderFailures}; cíl dodá jen to, čím se liší. Jádro se podle cíle nevětví.
 */
interface PdfRenderTarget
{
    /** Firma, za kterou systém renderuje. */
    public function renderCompanyId(): string;

    /** Zdroj PDF, nebo `null`, když se nemá renderovat (cíl PDF má, nebo ho mít nesmí). Volá se mimo kontext firmy. */
    public function source(): ?PdfSource;

    /**
     * Komu soubor PDF patří a jak dlouho se uchová; volá se až po renderu.
     *
     * @return array{string, string, string} typ a ID předmětu souboru, třída uchování
     */
    public function storedAs(): array;

    /** Akce, která zapíše hotový render (jen systém, jen soubor předmětu se sedícím otiskem). */
    public function recordRender(string $fileId, string $sha256, string $templateVersion, string $rendererVersion): Action;

    /** Klíč idempotence zápisu renderu. */
    public function recordKey(): string;

    /** Akce, která zapíše, že pokusy došly; `$kind` je druh výjimky ({@see RenderFailures::kind()}). */
    public function recordFailure(int $attempts, string $kind): Action;

    /** Čeká na PDF převzatý úkol: má ho zákazník dostat, nebo mu zpráva s ním už odešla? Volá se v kontextu firmy. */
    public function awaited(): bool;

    /**
     * Oznámení řemeslníkovi podle výsledku akce selhání, nebo `null` (PDF mezitím vzniklo, není kde oznámit).
     * Klíč a o čem je, dá {@see RenderFailures::key()} a {@see RenderFailures::about()}. Volá se v kontextu firmy.
     *
     * @param  array<string, mixed>  $failure  výsledek {@see self::recordFailure()}
     * @param  bool  $awaited  {@see self::awaited()}
     */
    public function failureNotice(array $failure, bool $awaited): ?RaiseProposal;

    /**
     * Text chyby do logu aplikace a ID cíle k ní.
     *
     * @return array{string, array<string, string>}
     */
    public function failureLog(): array;
}
