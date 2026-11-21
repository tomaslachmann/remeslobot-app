<?php

namespace App\Domain\Actions\Risk\RequestUntilGranted;

/**
 * Značka třídy rizika „žádost, dokud řemeslník oblast nepovolí“ ({@see RequestUntilGrantedRisk}):
 * úkon, jehož výsledek bez povolení sám čeká na rozhodnutí řemeslníka (podržení termínu čeká na
 * jeho potvrzení), s povolením je to závazek (rovnou domluvený termín). Nebo úkon, o kterém řemeslník
 * už rozhodl: zákazník přijme čas, který řemeslník sám schválil (ADR 0041, upřesnění z #1083). Nebo přání
 * zákazníka o vlastní čekající žádosti, které nic neslibuje: zákazník ji v rozhovoru odvolá (#1210).
 */
interface RequestUntilGranted {}
