<?php

namespace App\Domain\Actions\Risk\RequestUntilGranted;

/**
 * Značka třídy rizika „žádost, dokud řemeslník oblast nepovolí“ ({@see RequestUntilGrantedRisk}):
 * úkon, jehož výsledek bez povolení sám čeká na rozhodnutí řemeslníka (podržení termínu čeká na
 * jeho potvrzení), s povolením je to závazek (rovnou domluvený termín).
 */
interface RequestUntilGranted {}
