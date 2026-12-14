<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration {
    public function up(): void
    {
        // The live database already has this column; it was added in phpMyAdmin.
        if (Schema::hasColumn('vehicles', 'payment_frequency')) {
            return;
        }

        Schema::table('vehicles', function (Blueprint $table) {
            $table->string('payment_frequency', 10)->default('daily');
        });
    }

    public function down(): void
    {
        Schema::table('vehicles', function (Blueprint $table) {
            $table->dropColumn('payment_frequency');
        });
    }
};
