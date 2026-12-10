<?php

namespace App\Support\Time;

use RuntimeException;

/**
 * Tabulka svátků nepokrývá rok úplně ({@see DatabaseHolidayCalendar}): den toho roku se nesmí tvářit
 * jako pracovní. Samostatný typ, aby volající (nástroj pro model) uměl odlišit chybějící rok od chyby databáze.
 */
final class HolidaysNotCovered extends RuntimeException {}
