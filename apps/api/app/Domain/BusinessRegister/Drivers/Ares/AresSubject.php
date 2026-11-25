<?php

namespace App\Domain\BusinessRegister\Drivers\Ares;

use App\Domain\BusinessRegister\BusinessAddress;
use App\Domain\BusinessRegister\Ico;
use App\Domain\BusinessRegister\InvalidIco;
use App\Domain\BusinessRegister\InvalidLegalForm;
use App\Domain\BusinessRegister\LegalForm;
use App\Domain\BusinessRegister\RegisteredBusiness;

/**
 * Převod `EkonomickySubjekt` z ARES REST API v3 na {@see RegisteredBusiness}. Skládá jen
 * strukturovaná pole registru, text nerozkládá. Mapování starého `AresService` doplněné podle
 * `docs/fable/navrh.md` o písmeno orientačního čísla, pražský obvod a plátce DPH.
 */
final class AresSubject
{
    /** Aktivní registrace plátce DPH i skupiny DPH (číselník ARES StavZdroje). */
    private const string ACTIVE = 'AKTIVNI';

    /** Datový zdroj veřejného rejstříku (číselník ARES DatovyZdroj). */
    private const string PUBLIC_REGISTER = 'vr';

    /**
     * Subjekt, nebo null, když v odpovědi chybí IČO nebo obchodní jméno (třeba subjekt bez
     * přiděleného IČO), případně IČO nemá platný tvar.
     *
     * @param  array<mixed>  $subject
     */
    public static function business(array $subject): ?RegisteredBusiness
    {
        $ico = self::string($subject, 'ico');
        $name = self::string($subject, 'obchodniJmeno');
        if ($ico === null || $name === null) {
            return null;
        }
        try {
            $ico = Ico::parse($ico);
        } catch (InvalidIco) {
            return null;
        }
        $seat = self::object($subject, 'sidlo');
        $registrations = self::object($subject, 'seznamRegistraci') ?? [];
        // Člen skupiny DPH je plátce a na dokladech uvádí DIČ skupiny (rozhodnutí zakladatele v #74).
        // Vlastní DIČ člena na doklad nepatří: bez DIČ skupiny zůstane DIČ prázdné a převzetí
        // odmítne akce (plátce bez DIČ).
        $group = self::string($registrations, 'stavZdrojeSkDph') === self::ACTIVE;
        $legalForm = self::legalForm($subject);
        $publicRegister = self::string($registrations, 'stavZdrojeVr') === self::ACTIVE;

        return new RegisteredBusiness(
            ico: $ico,
            name: $name,
            dic: self::string($subject, $group ? 'dicSkDph' : 'dic'),
            vatPayer: $group || self::string($registrations, 'stavZdrojeDph') === self::ACTIVE,
            address: $seat === null ? null : self::address($seat),
            legalForm: $legalForm,
            establishedOn: self::string($subject, 'datumVzniku'),
            ceasedOn: self::string($subject, 'datumZaniku'),
            legalFormName: AresCatalog::legalForm($legalForm),
            economicActivities: AresCatalog::activities($subject['czNace'] ?? null),
            // Značka jen při aktivním zápisu ve veřejném rejstříku: vymazaný subjekt může mít v `dalsiUdaje` starou (review #1489 S1).
            fileNumber: $publicRegister ? self::fileNumber($subject) : null,
            inTradeRegisterOnly: self::string($registrations, 'stavZdrojeRzp') === self::ACTIVE && ! $publicRegister,
        );
    }

    /**
     * Spisová značka ve veřejném rejstříku z `dalsiUdaje` (zdroj `vr`), jak ji ARES dává; bez ní null.
     *
     * @param  array<mixed>  $subject
     */
    private static function fileNumber(array $subject): ?string
    {
        $details = $subject['dalsiUdaje'] ?? null;
        foreach (is_array($details) ? $details : [] as $detail) {
            $number = is_array($detail) && self::string($detail, 'datovyZdroj') === self::PUBLIC_REGISTER ? self::string($detail, 'spisovaZnacka') : null;
            if ($number !== null) {
                return $number;
            }
        }

        return null;
    }

    /**
     * Kód právní formy; chybný kód z registru se zahodí, aby nebránil potvrzení ostatních údajů.
     *
     * @param  array<mixed>  $subject
     */
    private static function legalForm(array $subject): ?LegalForm
    {
        $code = self::string($subject, 'pravniForma');
        try {
            return $code === null ? null : LegalForm::parse($code);
        } catch (InvalidLegalForm) {
            return null;
        }
    }

    /**
     * Ulice, u obce bez ulic část obce (adresa „Ochoz 56“); obec v Praze jako městský obvod.
     *
     * @param  array<mixed>  $seat
     */
    private static function address(array $seat): BusinessAddress
    {
        return new BusinessAddress(
            street: self::string($seat, 'nazevUlice') ?? self::string($seat, 'nazevCastiObce') ?? self::string($seat, 'nazevObce'),
            buildingNumber: self::buildingNumber($seat),
            city: self::string($seat, 'nazevMestskehoObvodu') ?? self::string($seat, 'nazevObce'),
            postalCode: self::postalCode($seat),
            country: self::string($seat, 'kodStatu'),
        );
    }

    /**
     * Číslo domovní, za lomítkem orientační s písmenem („1522/53a“). Bez strukturovaného čísla
     * zůstane nestrukturované číslo z registru.
     *
     * @param  array<mixed>  $seat
     */
    private static function buildingNumber(array $seat): ?string
    {
        $house = $seat['cisloDomovni'] ?? null;
        if (! is_int($house)) {
            return self::string($seat, 'cisloDoAdresy');
        }
        $orientation = $seat['cisloOrientacni'] ?? null;

        return is_int($orientation) ? "{$house}/{$orientation}".(self::string($seat, 'cisloOrientacniPismeno') ?? '') : (string) $house;
    }

    /**
     * ARES vrací PSČ jako číslo; zahraniční nebo nestandardní je v `pscTxt`.
     *
     * @param  array<mixed>  $seat
     */
    private static function postalCode(array $seat): ?string
    {
        $code = $seat['psc'] ?? null;

        return is_int($code) ? str_pad((string) $code, 5, '0', STR_PAD_LEFT) : self::string($seat, 'pscTxt');
    }

    /**
     * @param  array<mixed>  $data
     * @return array<mixed>|null
     */
    private static function object(array $data, string $key): ?array
    {
        $value = $data[$key] ?? null;

        return is_array($value) ? $value : null;
    }

    /** @param  array<mixed>  $data */
    private static function string(array $data, string $key): ?string
    {
        $value = $data[$key] ?? null;

        return is_string($value) && $value !== '' ? $value : null;
    }
}
