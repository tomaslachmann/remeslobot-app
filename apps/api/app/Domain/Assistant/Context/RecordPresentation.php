<?php

namespace App\Domain\Assistant\Context;

enum RecordPresentation: string
{
    case Full = 'full';
    case Stale = 'stale';
    case Marker = 'marker';
}
