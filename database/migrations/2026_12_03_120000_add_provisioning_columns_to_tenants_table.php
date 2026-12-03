<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Additive only. Existing rows stay active, with no failure message and
     * provisioning_owns_database false, so they are not re-provisioned.
     */
    public function up(): void
    {
        Schema::table('tenants', function (Blueprint $table) {
            $table->timestamp('provisioning_failed_at')->nullable()->after('suspended_at');
            $table->string('provisioning_error', 255)->nullable()->after('provisioning_failed_at');
            $table->boolean('provisioning_owns_database')->default(false)->after('provisioning_error');
        });
    }

    public function down(): void
    {
        Schema::table('tenants', function (Blueprint $table) {
            $table->dropColumn([
                'provisioning_failed_at',
                'provisioning_error',
                'provisioning_owns_database',
            ]);
        });
    }
};
