<?php

namespace Tests\Support\Assistant;

use App\Domain\Assistant\Tools\AnswerSchemaTool;

/**
 * Nástroj na odpověď jen pro test rozpočtu schémat: {@see StrictCatalogTool} se značkou
 * {@see AnswerSchemaTool}.
 */
final readonly class AnswerCatalogTool extends StrictCatalogTool implements AnswerSchemaTool {}
