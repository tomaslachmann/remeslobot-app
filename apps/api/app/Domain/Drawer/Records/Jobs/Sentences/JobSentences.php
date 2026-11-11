<?php

namespace App\Domain\Drawer\Records\Jobs\Sentences;

use App\Domain\Drawer\DrawerServiceProvider;
use App\Domain\Drawer\Records\Jobs\JobFacts;
use App\Support\Registry\NamedRegistry;

/**
 * Registr vět stavu zakázky (pod {@see DrawerServiceProvider::JOB_SENTENCES}). Pořadí registrace
 * je přednost: zakázka dostane první větu, která na ni platí. Jádro se podle věty nevětví,
 * nová věta je nový modul a registrace.
 *
 * @extends NamedRegistry<JobSentence>
 */
final class JobSentences extends NamedRegistry
{
    /** Jméno první věty, která na fakta platí; `null`, když žádná (aplikace ukáže slovo stavu). */
    public function of(JobFacts $facts): ?string
    {
        foreach ($this->all() as $sentence) {
            if ($sentence->applies($facts)) {
                return $sentence->name();
            }
        }

        return null;
    }

    protected function kind(): string
    {
        return 'Věta stavu zakázky';
    }

    protected function type(): string
    {
        return JobSentence::class;
    }
}
