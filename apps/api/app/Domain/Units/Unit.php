<?php

namespace App\Domain\Units;

/** Pevná jednotka ceníku a dokladů (CONTEXT: Jednotka; rozhodnutí zakladatele #123). */
enum Unit: string
{
    case Metre = 'metre';
    case SquareMetre = 'square_metre';
    case CubicMetre = 'cubic_metre';
    case Piece = 'piece';
    case Package = 'package';
    case Hour = 'hour';
    case Day = 'day';
    case Kilogram = 'kilogram';
    case Tonne = 'tonne';
    case Litre = 'litre';
    case LumpSum = 'lump_sum';
    case Kilometre = 'kilometre';
    case Set = 'set';
    case Roll = 'roll';

    public function label(): string
    {
        return match ($this) {
            self::Metre => 'm', self::SquareMetre => 'm²', self::CubicMetre => 'm³',
            self::Piece => 'ks', self::Package => 'bal.', self::Hour => 'h', self::Day => 'den',
            self::Kilogram => 'kg', self::Tonne => 't', self::Litre => 'l', self::LumpSum => 'paušál',
            self::Kilometre => 'km', self::Set => 'kpl', self::Roll => 'role',
        };
    }

    /**
     * UN/ECE Rec 20; XPK a XRO jsou kódy Rec 21 s předponou X podle konvence Peppol. ISDOC ho píše jako
     * jednotku množství položky (`InvoicedQuantity/@unitCode`, #270).
     */
    public function documentCode(): string
    {
        return match ($this) {
            self::Metre => 'MTR', self::SquareMetre => 'MTK', self::CubicMetre => 'MTQ',
            self::Piece => 'H87', self::Package => 'XPK', self::Hour => 'HUR', self::Day => 'DAY',
            self::Kilogram => 'KGM', self::Tonne => 'TNE', self::Litre => 'LTR', self::LumpSum => 'LS',
            self::Kilometre => 'KMT', self::Set => 'SET', self::Roll => 'XRO',
        };
    }

    /** @return list<string> */
    public static function values(): array
    {
        return array_column(self::cases(), 'value');
    }
}
