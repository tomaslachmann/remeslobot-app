<?php

namespace App\Domain\Drawer\Sections\Jobs;

use App\Domain\Drawer\Sections\Section;

/** Přihrádka Zakázky (vize 5.7): rozdělané a hotové zakázky. Obsah čte #289. */
final class JobsSection implements Section
{
    public function name(): string
    {
        return 'jobs';
    }
}
