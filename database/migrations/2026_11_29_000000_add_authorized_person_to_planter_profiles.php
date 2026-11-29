<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * The person authorized to receive a planter's Check Vouchers: printed as the payee in place of the
 * planter's name (the planter's own name stays as it is). A receiver set on one voucher of a group still wins.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (!Schema::hasColumn('planter_profiles', 'authorized_person')) {
            Schema::table('planter_profiles', function (Blueprint $table) {
                $table->string('authorized_person')->nullable()->after('planter_name');
            });
        }
    }

    public function down(): void
    {
        if (Schema::hasColumn('planter_profiles', 'authorized_person')) {
            Schema::table('planter_profiles', function (Blueprint $table) {
                $table->dropColumn('authorized_person');
            });
        }
    }
};
