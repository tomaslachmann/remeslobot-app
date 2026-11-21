<?php

namespace App\Domain\Assistant\Subjects;

/**
 * Subjekt, jehož tah smí vyvolat zamyšlení nad jiným subjektem (`wake_subject`, #263): porada nad firmou. Tah
 * nad člověkem nebo zakázkou to nesmí, jinak by se podněty mezi subjekty zacyklily. Kód se podle druhu
 * subjektu nevětví, ptá se jen na tuhle schopnost, jako u {@see AddressedProposals}.
 */
interface WakesOtherSubjects {}
