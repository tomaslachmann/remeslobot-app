<?php

namespace App\Domain\Rooms\Outbound\TemplateSubjects;

use App\Domain\Rooms\RoomMessage;
use App\Domain\Rooms\RoomsServiceProvider;
use App\Support\Registry\Named;

/**
 * Věcný předmět e-mailu ze šablony zprávy (nabídka, faktura, termín…), bez modelu: modul v modulu šablony registrovaný
 * pod {@see RoomsServiceProvider::TEMPLATE_SUBJECTS}. Jméno je jméno šablony (`room_messages.template`); šablona bez
 * modulu dostane předmět jako volná zpráva. Předmět skládá kód z údajů zprávy (klíč, odkaz), ne model. Doklady,
 * nabídka a protokol mají společný základ `CustomerPortal\Messages\Subject\PortalTemplateSubject` (#2007).
 */
interface TemplateSubject extends Named
{
    /** Předmět zprávy `$message` této šablony; čte ve firmě z `CompanyContext::run()` volajícího. */
    public function of(RoomMessage $message): string;
}
