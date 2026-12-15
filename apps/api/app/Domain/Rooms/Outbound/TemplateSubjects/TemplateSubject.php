<?php

namespace App\Domain\Rooms\Outbound\TemplateSubjects;

use App\Domain\Rooms\RoomMessage;
use App\Domain\Rooms\RoomsServiceProvider;
use App\Support\Registry\Named;

/**
 * Věcný předmět e-mailu ze šablony zprávy (nabídka, faktura, termín…), bez modelu: modul v modulu šablony registrovaný
 * pod {@see RoomsServiceProvider::TEMPLATE_SUBJECTS}. Jméno je jméno šablony (`room_messages.template`); šablona bez
 * modulu dostane předmět jako volná zpráva. Předmět skládá kód z údajů zprávy (tvrzení, odkaz), ne model.
 *
 * TODO(#2007): předměty dokladů (nabídka, faktura, protokol) jako moduly tohoto rozhraní.
 */
interface TemplateSubject extends Named
{
    /** Předmět zprávy `$message` této šablony; čte ve firmě z `CompanyContext::run()` volajícího. */
    public function of(RoomMessage $message): string;
}
