<?php

namespace App\Http\OpenApi\Rejections;

use App\Http\OpenApi\Names\Registries\RejectionCodeName;
use Dedoc\Scramble\Support\Generator\Components;
use Dedoc\Scramble\Support\Generator\Reference;
use Dedoc\Scramble\Support\Generator\Schema;
use Dedoc\Scramble\Support\Generator\Types\IntegerType;
use Dedoc\Scramble\Support\Generator\Types\ObjectType;
use Dedoc\Scramble\Support\Generator\Types\StringType;
use Dedoc\Scramble\Support\Generator\Types\Type;

/**
 * Sdílená schémata těla odmítnutí (`Rejection`) a chyby validace (`ValidationError`)
 * v `components/schemas`. Tělo s tvarem odmítnutí nahradí odkaz; validace odkaz dostane
 * už v odpovědi na `ValidationException`.
 */
final readonly class RejectionSchemas
{
    public const string REJECTION = 'Rejection';

    public const string VALIDATION_ERROR = 'ValidationError';

    public const string REJECTION_CODE = 'RejectionCode';

    private const array REJECTION_FIELDS = ['code', 'message', 'retry_after'];

    public function __construct(public Components $components) {}

    /** Odkaz na `Rejection`; tvar odpovídá handleru v `bootstrap/app.php`, `ActionFailure` i `SignInError`. */
    public function rejection(): Reference
    {
        if (! $this->components->hasSchema(self::REJECTION)) {
            $body = new ObjectType;
            $body->addProperty('code', (new StringType)->setDescription(
                'Stálý strojový kód důvodu. Kódy, podle kterých aplikace jedná, vypisuje `RejectionCode`; jiný kód aplikace snese a ukáže `message`.',
            ));
            $body->addProperty('message', (new StringType)->setDescription('Text pro člověka.'));
            $body->addProperty('retry_after', (new IntegerType)->nullable(true)->setDescription(
                'Jen u 429: za kolik sekund to zkusit znovu (stejně jako hlavička `Retry-After`). U 409 a 422 chybí nebo je `null`.',
            ));
            $body->setRequired(['code', 'message']);
            $this->add(self::REJECTION, $body);
            $this->add(self::REJECTION_CODE, (new StringType)->enum(RejectionCodeName::names())->setDescription(
                'Kódy odmítnutí, podle kterých aplikace jedná (`Rejection.code`). Výčet je otevřený: server může poslat i jiný kód.',
            ));
        }

        return new Reference('schemas', self::REJECTION, $this->components);
    }

    /** Odkaz na `ValidationError`; tvar těla validace dodá Scramble ({@see ValidationErrorResponse}). */
    public function validationError(Type $body): Reference
    {
        if (! $this->components->hasSchema(self::VALIDATION_ERROR)) {
            $this->add(self::VALIDATION_ERROR, $body);
        }

        return new Reference('schemas', self::VALIDATION_ERROR, $this->components);
    }

    /** Tělo s tvarem odmítnutí zastoupí odkaz na `Rejection`, jiné tělo zůstane, jak je. */
    public function shared(Type $body): Type
    {
        return self::isRejection($body) ? $this->rejection() : $body;
    }

    /** Má tělo tvar odmítnutí (`code`, `message`, případně `retry_after`)? */
    public static function isRejection(Type $body): bool
    {
        if ($body instanceof Reference) {
            return $body->referenceType === 'schemas' && $body->fullName === self::REJECTION;
        }
        if (! $body instanceof ObjectType || $body->additionalProperties !== null) {
            return false;
        }
        $fields = self::fields($body);
        $retryAfter = $body->hasProperty('retry_after') ? $body->getProperty('retry_after') : new IntegerType;

        return array_diff($fields, self::REJECTION_FIELDS) === []
            && in_array('code', $fields, true) && $body->getProperty('code') instanceof StringType
            && in_array('message', $fields, true) && $body->getProperty('message') instanceof StringType
            && $retryAfter instanceof IntegerType;
    }

    /** @return list<string> seřazená jména polí */
    private static function fields(ObjectType $body): array
    {
        $fields = array_map(strval(...), array_keys($body->properties));
        sort($fields);

        return $fields;
    }

    private function add(string $name, Type $body): void
    {
        /** @var Schema $schema */
        $schema = Schema::fromType($body);
        $this->components->addSchema($name, $schema);
    }
}
