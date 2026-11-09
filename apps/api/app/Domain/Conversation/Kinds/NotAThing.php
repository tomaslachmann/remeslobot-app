<?php

namespace App\Domain\Conversation\Kinds;

use App\Domain\Conversation\Things\Things;

/**
 * Druh záznamu, který zapisuje systém, ale říká, co udělal řemeslník sám: do {@see Things} se nepočítá,
 * takže kvůli němu nepřibude věc dne ani věta o změnách.
 */
interface NotAThing extends EntryKind {}
