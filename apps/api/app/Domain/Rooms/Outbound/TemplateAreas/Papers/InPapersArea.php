<?php

namespace App\Domain\Rooms\Outbound\TemplateAreas\Papers;

use App\Domain\Actions\Risk\ActsInternally;

/** Značka typu v oblasti posílání dokumentů ({@see PapersArea}, #2288): povolení oblasti platí pro typ jen s ní. */
interface InPapersArea extends ActsInternally {}
