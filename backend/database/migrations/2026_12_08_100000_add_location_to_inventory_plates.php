<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // Où la plaque a été lue pendant le tour : pour retrouver une voiture sur le parking.
        Schema::table('inventory_plates', function (Blueprint $table) {
            $table->decimal('lat', 10, 7)->nullable();
            $table->decimal('lng', 10, 7)->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('inventory_plates', function (Blueprint $table) {
            $table->dropColumn(['lat', 'lng']);
        });
    }
};
