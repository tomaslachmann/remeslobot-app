<?php

namespace App\Http\OpenApi\Json;

/**
 * JSON objekt, jehož tvar určuje modul (obsah návrhu podle druhu, odpověď na návrh). Pole
 * s PHPDoc typem `JsonObject` kontrakt popíše sdíleným schématem objektu s hodnotami JSON
 * ({@see JsonObjectToSchema}), ne jako neomezené schéma, které `check:openapi` odmítne.
 * Jen značka pro kontrakt, instance nevzniká.
 */
interface JsonObject {}
