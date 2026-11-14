<?php

namespace App\Domain\Assistant\Tools;

use App\Domain\Ai\OutputSchema;
use App\Domain\Ai\SchemaBudget;
use App\Domain\Ai\Tool;
use App\Domain\Assistant\Internal\TurnAnswer;

/**
 * Značka nástroje na odpověď, jehož schéma jde i jako schéma odpovědi ({@see OutputSchema}): model,
 * který skončí textem bez nástroje, dostane vynucené volání, když ho režim chce ({@see TurnAnswer}).
 * Schéma odpovědi se odvozuje z parametrů nástroje na jednom místě ({@see TurnTools::answerSchema()}), takže se nerozejdou.
 *
 * Vynucené volání jde bez strict nástrojů, proto se jeho rozpočet počítá zvlášť od requestu s nástroji
 * ({@see SchemaBudget}, {@see TurnTools::answerBudgets()}): sečtení obojího do jednoho requestu
 * by překročilo limit unionů, i když se oba requesty nikdy nepošlou spolu. Nestrict nástroj do requestu
 * s nástroji nepatří, do vynuceného volání ano ({@see Tool::$strict}).
 */
interface AnswerSchemaTool extends TurnTool {}
