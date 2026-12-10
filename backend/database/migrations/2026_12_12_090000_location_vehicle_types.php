<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/** Un lieu peut n'accepter que certains types de véhicules ; ses zones sans type reprennent les siens. */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('inventory_locations', fn (Blueprint $table) => $table->json('vehicle_types')->nullable()->after('name'));
    }

    public function down(): void
    {
        Schema::table('inventory_locations', fn (Blueprint $table) => $table->dropColumn('vehicle_types'));
    }
};
