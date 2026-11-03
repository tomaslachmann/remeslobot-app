<?php

namespace App\Domain\Files\Scanning;

use RuntimeException;

/** Kontrolu nejde teď provést; soubor zůstává nedostupný a kontrola se zopakuje. */
final class ScannerUnavailable extends RuntimeException {}
