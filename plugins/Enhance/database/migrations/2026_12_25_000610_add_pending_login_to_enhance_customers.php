<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /** The login made for a new customer until it is its owner, so a set up that stopped in between goes on with it. */
    public function up(): void
    {
        Schema::table('enhance_customers', function (Blueprint $table) {
            $table->string('pending_login_id')->nullable()->after('org_id');
        });
    }

    public function down(): void
    {
        Schema::table('enhance_customers', function (Blueprint $table) {
            $table->dropColumn('pending_login_id');
        });
    }
};
