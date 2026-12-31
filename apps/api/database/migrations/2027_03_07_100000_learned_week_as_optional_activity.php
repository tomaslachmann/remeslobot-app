<?php

use App\Support\Database\DefaultActivityAgreement;
use Illuminate\Database\Migrations\Migration;

/** Týdenní shrnutí jde vypnout dohodou (#2540): stávající firmy ho dostanou zapnuté. Řádek plánu už mají. */
return new class extends Migration
{
    public function up(): void
    {
        $this->agreement()->write();
    }

    /** Zapomene i to, že si řemeslník shrnutí vypnul; po novém běhu ho má zase zapnuté. */
    public function down(): void
    {
        $this->agreement()->remove();
    }

    private function agreement(): DefaultActivityAgreement
    {
        return new DefaultActivityAgreement('learned_week', 'Každý pátek mi posílej týdenní shrnutí.');
    }
};
