<?php

namespace App\Domain\Jobs;

/**
 * Stav zakázky (CONTEXT: Stav zakázky): kde je práce. Peníze do něj nepatří, ty nese stav
 * úhrady. Přechody mezi stavy drží {@see JobStatusPolicy}.
 */
enum JobStatus: string
{
    case Enquiry = 'enquiry';
    case Quoted = 'quoted';
    case Agreed = 'agreed';
    case InProgress = 'in_progress';
    case Completed = 'completed';
    case Lost = 'lost';
    case Cancelled = 'cancelled';
}
