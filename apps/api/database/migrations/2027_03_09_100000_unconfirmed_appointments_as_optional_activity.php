<?php

use App\Support\Database\DefaultActivityAgreement;
use Illuminate\Database\Migrations\Migration;

/** Uvolňování nepotvrzených termínů jde vypnout dohodou (#2540): stávající firmy ho dostanou zapnuté. */
return new class extends Migration
{
    public function up(): void
    {
        $this->agreement()->write();
    }

    /** Zapomene i to, že si řemeslník uvolňování vypnul; po novém běhu ho má zase zapnuté. */
    public function down(): void
    {
        $this->agreement()->remove();
    }

    private function agreement(): DefaultActivityAgreement
    {
        return new DefaultActivityAgreement('unconfirmed_appointments', 'Nepotvrzené termíny po uplynutí lhůty uvolňuj.');
    }
};
