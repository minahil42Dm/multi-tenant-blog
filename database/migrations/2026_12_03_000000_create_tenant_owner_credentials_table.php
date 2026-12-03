<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * One row per tenant that has a default owner. `password` holds the generated first-admin
     * password encrypted with the app key, and is cleared once the owner changes it.
     * `tenant_user_id` is the owner's id in the tenant database, so it has no foreign key.
     */
    public function up(): void
    {
        Schema::create('tenant_owner_credentials', function (Blueprint $table) {
            $table->id();
            $table->string('tenant_id')->unique();
            $table->unsignedBigInteger('tenant_user_id');
            $table->text('password')->nullable();
            $table->timestamps();

            $table->foreign('tenant_id')->references('id')->on('tenants')->cascadeOnUpdate()->cascadeOnDelete();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('tenant_owner_credentials');
    }
};
