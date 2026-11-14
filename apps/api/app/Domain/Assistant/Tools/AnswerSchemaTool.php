<?php

namespace App\Domain\Assistant\Tools;

use App\Domain\Ai\OutputSchema;
use App\Domain\Ai\SchemaBudget;
use App\Domain\Ai\Tool;

/**
 * Nástroj na odpověď, který své schéma vydává i jako schéma odpovědi ({@see OutputSchema}): model,
 * který skončí textem bez nástroje, ho dostane k vynucenému volání (#216). Schéma je jedno a totéž
 * jako parametry nástroje ({@see Tool::$parametersSchema}), takže se nerozejdou.
 *
 * Vynucené volání jde bez strict nástrojů, proto se jeho rozpočet počítá zvlášť od requestu s nástroji
 * ({@see SchemaBudget}, {@see TurnTools::answerBudget()}): sečtení obojího do jednoho requestu
 * by překročilo limit unionů, i když se oba requesty nikdy nepošlou spolu.
 */
interface AnswerSchemaTool extends TurnTool
{
    public function answerSchema(): OutputSchema;
}
