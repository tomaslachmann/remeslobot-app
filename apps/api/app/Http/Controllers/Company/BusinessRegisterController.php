<?php

namespace App\Http\Controllers\Company;

use App\Domain\BusinessRegister\RegisterSearch;
use App\Http\Controllers\Controller;
use App\Http\Requests\Company\BusinessRegisterSearchRequest;
use App\Http\Resources\BusinessRegister\LookupResource;
use Dedoc\Scramble\Attributes\Response;

final class BusinessRegisterController extends Controller
{
    /**
     * Najde subjekt v registru (ARES) podle IČO, nebo podle jména.
     *
     * Jméno jde do registru beze změny. Když registr nikoho nenajde, najde příliš mnoho shod nebo
     * neodpovídá, odpověď je pořád 200 se stavem, aby seznámení mohlo pokračovat jinou cestou.
     * Neplatné IČO je odmítnutí `invalid_ico`.
     */
    #[Response(422, 'Neplatný vstup (`errors`), nebo odmítnutí s kódem (`code`).', type: 'array{message: string, errors: array<string, list<string>>}|array{code: string, message: string}')]
    #[Response(429, 'Příliš mnoho dotazů do registru (`rate_limited`).', type: 'array{code: string, message: string}')]
    public function __invoke(BusinessRegisterSearchRequest $request, RegisterSearch $search): LookupResource
    {
        $ico = $request->query('ico');

        return new LookupResource(is_string($ico) ? $search->byIco($ico) : $search->byName($request->string('name')->value()));
    }
}
