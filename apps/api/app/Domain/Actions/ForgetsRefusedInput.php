<?php

namespace App\Domain\Actions;

/**
 * Užší značka akce, jejíž neprovedený pokus nesmí ve firmě nechat vstup vůbec: nese data, která server právě odmítl
 * přijmout (otisky kontaktů po odebrání přístupu, #1636). Vstup každého odmítnutí i zastaralé verze se vyprázdní hned
 * ({@see InvocationInput::afterRefusal()}); záznam, výsledek a důvod zůstanou a opakování se stejným klíčem jde dál.
 */
interface ForgetsRefusedInput extends ForgettableInput {}
