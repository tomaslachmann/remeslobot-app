<?php

namespace App\Domain\Jobs;

/**
 * Zdroj poptávky (CONTEXT: Zdroj poptávky): kanál, kterým přišla první zpráva zakázky,
 * nebo ruční založení řemeslníkem. Hodnoty kanálů odpovídají `Room` kanálům (#22).
 */
enum JobSource: string
{
    case Storefront = 'storefront';
    case Sms = 'sms';
    case Email = 'email';
    case Phone = 'phone';
    case Share = 'share';
    case Manual = 'manual';
}
