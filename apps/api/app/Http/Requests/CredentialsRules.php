<?php

namespace App\Http\Requests;

use App\Domain\Users\Methods\SignInMethod;
use App\Domain\Users\Methods\SignInMethods;
use Illuminate\Http\Request;

/**
 * Pravidla přihlašovacích údajů podle způsobu přihlášení z routy (`{method}`): každý modul
 * dodá svoje ({@see SignInMethod::rules()}), HTTP je nezná.
 */
final class CredentialsRules
{
    /** @return array<string, list<string>> */
    public static function for(Request $request): array
    {
        $methods = app(SignInMethods::class);
        $method = $request->route('method');
        $module = is_string($method) ? $methods->find($method) : null;
        if ($module !== null) {
            return $module->rules();
        }
        // Bez způsobu v routě (export dokumentace API): údaje všech způsobů, nepovinně.
        $rules = [];
        foreach ($methods->all() as $each) {
            foreach ($each->rules() as $field => $fieldRules) {
                $rules[$field] = ['sometimes', ...array_values(array_diff($fieldRules, ['required']))];
            }
        }

        return $rules;
    }

    /** @return array<string, mixed> */
    public static function credentials(Request $request): array
    {
        /** @var array<string, mixed> */
        return $request->only(array_keys(self::for($request)));
    }
}
