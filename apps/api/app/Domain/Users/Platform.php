<?php

namespace App\Domain\Users;

/** Platforma zařízení, na kterém běží mobilní aplikace. */
enum Platform: string
{
    case Ios = 'ios';
    case Android = 'android';
}
