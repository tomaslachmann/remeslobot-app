<?php

namespace App\Domain\Subscriptions\Arrears\Notices;

/** Kdy Bára o předplatném mluví; každá věta ({@see ArrearsNotice}) patří právě k jedné příležitosti. */
enum NoticeOccasion
{
    /** Zkušební období skončilo a firma právě přešla do úsporného režimu (#316). */
    case TrialEnded;

    /** Běží lhůty nezaplaceného předplatného (#320). */
    case Unpaid;

    /** Platba nezaplacení právě ukončila. */
    case Paid;
}
