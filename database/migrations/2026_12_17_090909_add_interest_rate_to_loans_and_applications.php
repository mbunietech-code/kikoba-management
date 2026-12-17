<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /** A rate agreed for one loan; empty means "use the loan product's rate". */
    public function up(): void
    {
        Schema::table('loan_applications', function (Blueprint $table) {
            $table->decimal('interest_rate', 5, 2)->nullable()->after('requested_period');
        });
        Schema::table('loans', function (Blueprint $table) {
            $table->decimal('interest_rate', 5, 2)->nullable()->after('interest_method');
        });
    }

    public function down(): void
    {
        Schema::table('loans', function (Blueprint $table) {
            $table->dropColumn('interest_rate');
        });
        Schema::table('loan_applications', function (Blueprint $table) {
            $table->dropColumn('interest_rate');
        });
    }
};
