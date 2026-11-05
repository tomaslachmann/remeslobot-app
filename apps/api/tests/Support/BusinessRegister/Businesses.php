<?php

namespace Tests\Support\BusinessRegister;

use App\Domain\BusinessRegister\BusinessAddress;
use App\Domain\BusinessRegister\BusinessRegister;
use App\Domain\BusinessRegister\Drivers\Fake\FakeBusinessRegister;
use App\Domain\BusinessRegister\EconomicActivity;
use App\Domain\BusinessRegister\Ico;
use App\Domain\BusinessRegister\LegalForm;
use App\Domain\BusinessRegister\RegisteredBusiness;
use PHPUnit\Framework\Assert;

/** Vymyšlené subjekty registru a fake registr, který testy používají místo ARES. */
final class Businesses
{
    public const string PRAGUE = '08812349';

    public const string LHOTA = '11111119';

    public static function fake(): FakeBusinessRegister
    {
        $register = app(BusinessRegister::class);
        Assert::assertInstanceOf(FakeBusinessRegister::class, $register, 'Testy běží s BUSINESS_REGISTER_DRIVER=fake.');

        return $register;
    }

    /** Plátce DPH v Praze. */
    public static function prague(): RegisteredBusiness
    {
        return new RegisteredBusiness(
            Ico::parse(self::PRAGUE), 'Jan Zkušební', 'CZ7801011234', true,
            new BusinessAddress('Zkušební', '1522/53a', 'Praha 6', '16200', 'CZ'), LegalForm::parse('101'), '2014-03-01', null,
            'Fyzická osoba podnikající dle živnostenského zákona', [new EconomicActivity('43330', 'Obkládání stěn a pokládání podlahových krytin')],
        );
    }

    /** Neplátce v obci bez ulic. */
    public static function lhota(): RegisteredBusiness
    {
        return new RegisteredBusiness(
            Ico::parse(self::LHOTA), 'Jan Zkušební', null, false,
            new BusinessAddress('Lhota', '56', 'Lhota', '79852', 'CZ'), LegalForm::parse('101'), '2009-05-12', null,
            'Fyzická osoba podnikající dle živnostenského zákona', null,
        );
    }
}
