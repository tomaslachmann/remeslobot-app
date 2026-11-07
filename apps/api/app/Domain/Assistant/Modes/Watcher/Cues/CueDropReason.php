<?php

namespace App\Domain\Assistant\Modes\Watcher\Cues;

enum CueDropReason: string
{
    case ReducedMode = 'reduced_mode';
    case SubjectClosed = 'subject_closed';
}
