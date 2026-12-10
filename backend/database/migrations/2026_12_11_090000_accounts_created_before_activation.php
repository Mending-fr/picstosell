<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Compte créé par un responsable (préparation d'un inventaire) avant que la personne ne l'active :
 * l'adresse e-mail peut manquer jusqu'à l'activation, et l'invitation pointe vers ce compte.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('users', function (Blueprint $t) {
            $t->string('email')->nullable()->change();
        });
        Schema::table('invitations', function (Blueprint $t) {
            $t->foreignId('user_id')->nullable()->after('group_id')->constrained()->cascadeOnDelete();
        });
    }

    public function down(): void
    {
        Schema::table('invitations', function (Blueprint $t) {
            $t->dropConstrainedForeignId('user_id');
        });
    }
};
