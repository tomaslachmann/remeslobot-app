<?php

namespace App\Domain\Drawer\Records;

use Illuminate\Database\Eloquent\Model;
use LogicException;
use ReflectionMethod;

/**
 * Kontrola hranice druhu při sestavení registru ({@see RecordKinds}): druh buď dotaz zužuje
 * v {@see RecordKind::excluded()}, nebo nese značku {@see NothingToExclude} s důvodem.
 */
final class ExclusionCheck
{
    /**
     * Pojistka proti opomenutí, ne důkaz hranice: čte zdroják `excluded()`, protože zvenčí se
     * prázdná hranice od hranice, která tomuhle aktérovi nic nevyřadila, nepozná. Druh se značkou
     * musí dotaz jen vrátit; druh bez značky na něm musí aspoň něco zavolat. Jestli vyřazuje to
     * pravé, hlídají testy druhu a review.
     *
     * @param  RecordKind<Model>  $kind
     *
     * @throws LogicException druh bez vyřazování i bez značky, nebo značka, která neplatí
     */
    public static function enforce(RecordKind $kind): void
    {
        $method = new ReflectionMethod($kind, 'excluded');
        $lines = is_string($method->getFileName()) ? file($method->getFileName()) : false;

        if ($lines === false || $method->getStartLine() === false || $method->getEndLine() === false) {
            throw new LogicException(sprintf('Zdroják %s::excluded() nejde přečíst, hranici nejde ověřit.', $kind::class));
        }

        $code = '';
        foreach (token_get_all('<?php '.implode('', array_slice($lines, $method->getStartLine() - 1, $method->getEndLine() - $method->getStartLine() + 1))) as $token) {
            $code .= is_array($token) ? (in_array($token[0], [T_COMMENT, T_DOC_COMMENT, T_WHITESPACE], true) ? '' : $token[1]) : $token;
        }

        $body = substr($code, (int) strpos($code, '{'));
        $query = '$'.$method->getParameters()[0]->getName();

        if (! $kind instanceof NothingToExclude) {
            if (! str_contains($body, "{$query}->")) {
                throw new LogicException(sprintf('Druh záznamu %s nic nevyřazuje a nemá značku %s s důvodem.', $kind->name(), NothingToExclude::class));
            }

            return;
        }

        if ($body !== "{return{$query};}") {
            throw new LogicException(sprintf('Druh záznamu %s nese značku %s, ale v excluded() dotaz jen nevrací; značku odeber.', $kind->name(), NothingToExclude::class));
        }
        if (trim($kind->nothingToExcludeBecause()) === '') {
            throw new LogicException(sprintf('Druh záznamu %s nese značku %s bez důvodu.', $kind->name(), NothingToExclude::class));
        }
    }
}
