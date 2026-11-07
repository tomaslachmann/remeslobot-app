<?php

namespace App\Domain\Assistant\Modes;

/**
 * Režim, ve kterém parťák mluví se zákazníkem jménem firmy: jen ten dostane ve vrstvě 4 scénář
 * (návrh §1.2, §2.2). `tradesman` ho nemá: tvrzení `tradesman_said` se porovnává s diktátem,
 * ne se scénářem, a kalendář čte nástroji.
 *
 * TODO(#45): hovor, až bude mít modul režimu. TODO(#224): Hlídač, až bude zákazníkovi psát přes `reply_customer`.
 */
interface ScriptedMode extends TurnMode {}
