<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // Lieux où le garage range ses voitures (parc, atelier…) : un inventaire se fait dans un lieu.
        Schema::create('inventory_locations', function (Blueprint $table) {
            $table->id();
            $table->foreignId('garage_id')->constrained()->cascadeOnDelete();
            $table->string('name', 60);
            $table->unsignedSmallInteger('position')->default(0);
            $table->timestamps();
        });
        Schema::table('inventories', function (Blueprint $table) {
            $table->foreignId('location_id')->nullable()->constrained('inventory_locations')->nullOnDelete();
        });
        // Heure de la dernière lecture de la plaque : deux tours en même temps, la lecture la plus récente donne la position.
        Schema::table('inventory_plates', function (Blueprint $table) {
            $table->timestamp('seen_at')->nullable()->index();
        });
        DB::table('inventory_plates')->update(['seen_at' => DB::raw('updated_at')]);
        // Photos refaites en une fois après un changement de décor.
        Schema::table('renders', function (Blueprint $table) {
            $table->string('batch', 36)->nullable()->index();
        });
    }

    public function down(): void
    {
        Schema::table('renders', fn (Blueprint $table) => $table->dropColumn('batch'));
        Schema::table('inventory_plates', fn (Blueprint $table) => $table->dropColumn('seen_at'));
        Schema::table('inventories', fn (Blueprint $table) => $table->dropConstrainedForeignId('location_id'));
        Schema::dropIfExists('inventory_locations');
    }
};
