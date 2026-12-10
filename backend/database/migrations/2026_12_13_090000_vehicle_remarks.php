<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/** Remarques sur l'état d'un véhicule, notées pendant un inventaire (pare-brise cassé, pneu crevé…). */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('vehicle_remarks', function (Blueprint $table) {
            $table->id();
            // Identifiant donné par le téléphone : un envoi répété (réseau coupé) ne crée pas de doublon.
            $table->string('uid', 64)->unique();
            $table->foreignId('garage_id')->constrained()->cascadeOnDelete();
            $table->foreignId('vehicle_id')->nullable()->constrained()->nullOnDelete();
            $table->foreignId('inventory_id')->nullable()->constrained()->nullOnDelete();
            $table->foreignId('campaign_id')->nullable()->constrained('inventory_campaigns')->cascadeOnDelete();
            $table->foreignId('location_id')->nullable()->constrained('inventory_locations')->nullOnDelete();
            $table->foreignId('zone_id')->nullable()->constrained('inventory_zones')->nullOnDelete();
            $table->foreignId('user_id')->nullable()->constrained()->nullOnDelete();
            $table->string('identifier', 20); // plaque ou VIN lu
            $table->json('tags')->nullable();
            $table->text('text')->nullable();
            $table->string('photo_path')->nullable();
            $table->timestamp('noted_at');
            $table->timestamps();
            $table->index(['vehicle_id', 'noted_at']);
            $table->index(['campaign_id', 'noted_at']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('vehicle_remarks');
    }
};
