<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Inventaire v2 : groupes de garages, droits par personne, paramètres hérités,
 * véhicules typés (VN, VO, VR, VD) hors showroom, lieux de groupe et zones,
 * inventaire complet (campagnes, import du stock, lectures, anomalies, validation) et journal.
 */
return new class extends Migration
{
    public function up(): void
    {
        // Groupe : réunit plusieurs garages (sociétés, sites) et fixe leurs paramètres par défaut.
        Schema::create('groups', function (Blueprint $table) {
            $table->id();
            $table->string('name');
            $table->json('settings')->nullable();
            $table->timestamps();
        });
        Schema::table('garages', function (Blueprint $table) {
            $table->foreignId('group_id')->nullable()->constrained()->nullOnDelete();
            // Réglages d'activité propres au garage (null = hérité du groupe). Seuls le groupe et Mending les changent.
            $table->json('module_settings')->nullable();
        });
        Schema::table('users', function (Blueprint $table) {
            $table->foreignId('group_id')->nullable()->constrained()->nullOnDelete();
            // Droits accordés ou retirés à la personne, en plus de ceux de son rôle : {"grant": [...], "revoke": [...]}.
            $table->json('permissions')->nullable();
        });
        // Accès d'une personne à d'autres garages que le sien (dans son groupe).
        Schema::create('garage_user', function (Blueprint $table) {
            $table->id();
            $table->foreignId('garage_id')->constrained()->cascadeOnDelete();
            $table->foreignId('user_id')->constrained()->cascadeOnDelete();
            $table->timestamps();
            $table->unique(['garage_id', 'user_id']);
        });
        Schema::table('invitations', function (Blueprint $table) {
            $table->foreignId('group_id')->nullable()->constrained()->nullOnDelete();
        });

        // Véhicules : un type toujours renseigné, présence au showroom facultative, VIN ou plaque.
        Schema::table('vehicles', function (Blueprint $table) {
            $table->string('type', 2)->default('VO')->index();
            $table->boolean('in_showroom')->default(true)->index();
            $table->string('source', 20)->default('manual'); // manual, dms_import
            $table->string('dms_dossier', 40)->nullable();
            $table->string('dms_location', 80)->nullable();
            $table->json('dms_data')->nullable();
            $table->timestamp('dms_seen_at')->nullable(); // présent dans le dernier export DMS
            $table->index(['garage_id', 'vin']);
        });
        Schema::table('vehicles', function (Blueprint $table) {
            $table->string('plate', 20)->nullable()->change();
        });

        // Lieux : d'un garage ou de tout un groupe ; découpés en zones qui acceptent certains types.
        Schema::table('inventory_locations', function (Blueprint $table) {
            $table->foreignId('group_id')->nullable()->constrained()->cascadeOnDelete();
        });
        Schema::table('inventory_locations', function (Blueprint $table) {
            $table->foreignId('garage_id')->nullable()->change();
        });
        Schema::create('inventory_zones', function (Blueprint $table) {
            $table->id();
            $table->foreignId('location_id')->constrained('inventory_locations')->cascadeOnDelete();
            $table->string('name', 60);
            $table->json('vehicle_types')->nullable(); // null ou [] = tous les types
            $table->unsignedSmallInteger('position')->default(0);
            $table->timestamps();
        });
        // Correspondance entre un « Lieu » du DMS et un garage (et un lieu) de picstosell.
        Schema::create('dms_location_mappings', function (Blueprint $table) {
            $table->id();
            $table->foreignId('group_id')->nullable()->constrained()->cascadeOnDelete();
            $table->foreignId('garage_id')->nullable()->constrained()->cascadeOnDelete(); // dossier propriétaire si pas de groupe
            $table->string('label', 80);
            $table->foreignId('target_garage_id')->constrained('garages')->cascadeOnDelete();
            $table->foreignId('location_id')->nullable()->constrained('inventory_locations')->nullOnDelete();
            $table->timestamps();
        });

        // Inventaire complet : une campagne sur un ou plusieurs garages.
        Schema::create('inventory_campaigns', function (Blueprint $table) {
            $table->id();
            $table->foreignId('group_id')->nullable()->constrained()->cascadeOnDelete();
            $table->foreignId('garage_id')->constrained()->cascadeOnDelete(); // garage depuis lequel elle a été créée
            $table->string('name', 120);
            $table->date('scheduled_on')->nullable();
            $table->string('status', 20)->default('draft'); // draft, counting, validating, validated
            $table->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('counting_started_at')->nullable();
            $table->timestamp('counting_closed_at')->nullable();
            $table->foreignId('counting_closed_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('validated_at')->nullable();
            $table->foreignId('validated_by')->nullable()->constrained('users')->nullOnDelete();
            $table->boolean('with_reserves')->default(false);
            $table->text('reserves')->nullable();
            $table->timestamps();
        });
        Schema::create('inventory_campaign_garage', function (Blueprint $table) {
            $table->id();
            $table->foreignId('campaign_id')->constrained('inventory_campaigns')->cascadeOnDelete();
            $table->foreignId('garage_id')->constrained()->cascadeOnDelete();
            $table->unique(['campaign_id', 'garage_id']);
        });
        Schema::create('inventory_imports', function (Blueprint $table) {
            $table->id();
            $table->foreignId('campaign_id')->constrained('inventory_campaigns')->cascadeOnDelete();
            $table->foreignId('user_id')->nullable()->constrained()->nullOnDelete();
            $table->string('filename');
            $table->string('type', 2)->nullable();
            $table->date('stock_date')->nullable();
            $table->string('status', 20)->default('preview'); // preview, applied, cancelled
            $table->json('rows');      // lignes lues, colonnes retenues seulement
            $table->json('report')->nullable();
            $table->timestamps();
        });
        // Stock théorique figé de la campagne.
        Schema::create('inventory_expected', function (Blueprint $table) {
            $table->id();
            $table->foreignId('campaign_id')->constrained('inventory_campaigns')->cascadeOnDelete();
            $table->foreignId('vehicle_id')->constrained()->cascadeOnDelete();
            $table->foreignId('garage_id')->constrained()->cascadeOnDelete();
            $table->foreignId('location_id')->nullable()->constrained('inventory_locations')->nullOnDelete();
            $table->foreignId('import_id')->nullable()->constrained('inventory_imports')->nullOnDelete();
            $table->string('type', 2);
            $table->string('dms_dossier', 40)->nullable();
            $table->string('dms_location', 80)->nullable();
            $table->timestamps();
            $table->unique(['campaign_id', 'vehicle_id']);
        });
        Schema::create('inventory_teams', function (Blueprint $table) {
            $table->id();
            $table->foreignId('campaign_id')->constrained('inventory_campaigns')->cascadeOnDelete();
            $table->string('name', 60);
            $table->timestamps();
        });
        Schema::create('inventory_team_members', function (Blueprint $table) {
            $table->id();
            $table->foreignId('team_id')->constrained('inventory_teams')->cascadeOnDelete();
            $table->foreignId('user_id')->constrained()->cascadeOnDelete();
            $table->unique(['team_id', 'user_id']);
        });
        Schema::create('inventory_team_zones', function (Blueprint $table) {
            $table->id();
            $table->foreignId('team_id')->constrained('inventory_teams')->cascadeOnDelete();
            $table->foreignId('zone_id')->nullable()->constrained('inventory_zones')->cascadeOnDelete();
            $table->foreignId('location_id')->nullable()->constrained('inventory_locations')->cascadeOnDelete(); // lieu entier
            $table->foreignId('garage_id')->constrained()->cascadeOnDelete();
        });

        // Tours : rattachés ou non à une campagne (sans campagne = inventaire simple).
        Schema::table('inventories', function (Blueprint $table) {
            $table->foreignId('campaign_id')->nullable()->constrained('inventory_campaigns')->cascadeOnDelete();
            $table->foreignId('zone_id')->nullable()->constrained('inventory_zones')->nullOnDelete();
            $table->foreignId('team_id')->nullable()->constrained('inventory_teams')->nullOnDelete();
        });
        Schema::table('inventory_plates', function (Blueprint $table) {
            $table->string('kind', 5)->default('plate'); // plate, vin
        });
        // Chaque lecture, une ligne : qui, quand, où. La plus récente fait foi.
        Schema::create('inventory_reads', function (Blueprint $table) {
            $table->id();
            $table->foreignId('inventory_id')->constrained()->cascadeOnDelete();
            $table->foreignId('inventory_plate_id')->nullable()->constrained('inventory_plates')->cascadeOnDelete();
            $table->foreignId('campaign_id')->nullable()->constrained('inventory_campaigns')->cascadeOnDelete();
            $table->foreignId('garage_id')->constrained()->cascadeOnDelete();
            $table->foreignId('vehicle_id')->nullable()->constrained()->nullOnDelete();
            $table->foreignId('user_id')->nullable()->constrained()->nullOnDelete();
            $table->foreignId('location_id')->nullable()->constrained('inventory_locations')->nullOnDelete();
            $table->foreignId('zone_id')->nullable()->constrained('inventory_zones')->nullOnDelete();
            $table->string('identifier', 20);
            $table->string('kind', 5)->default('plate');
            $table->string('paired', 20)->nullable(); // plaque lue avec ce VIN dans le même scan
            $table->string('device', 80)->nullable();
            $table->decimal('lat', 10, 7)->nullable();
            $table->decimal('lng', 10, 7)->nullable();
            $table->timestamp('read_at')->index();
            $table->boolean('late')->default(false); // arrivée après la clôture du comptage
            $table->timestamps();
            $table->index(['campaign_id', 'vehicle_id', 'read_at']);
        });

        // Fin d'inventaire : anomalies relevées et leur traitement.
        Schema::create('inventory_anomalies', function (Blueprint $table) {
            $table->id();
            $table->foreignId('campaign_id')->constrained('inventory_campaigns')->cascadeOnDelete();
            $table->string('key', 60);
            $table->string('kind', 20); // missing, other_site, not_in_stock, wrong_zone, id_mismatch, uncertain
            $table->foreignId('vehicle_id')->nullable()->constrained()->nullOnDelete();
            $table->string('identifier', 20)->nullable();
            $table->foreignId('garage_id')->nullable()->constrained()->nullOnDelete(); // garage concerné
            $table->json('details')->nullable();
            $table->timestamps();
            $table->unique(['campaign_id', 'key']);
        });
        Schema::create('inventory_resolutions', function (Blueprint $table) {
            $table->id();
            $table->foreignId('anomaly_id')->unique()->constrained('inventory_anomalies')->cascadeOnDelete();
            $table->string('outcome', 30);
            $table->string('reference', 80)->nullable(); // n° d'OR, de contrat…
            $table->text('comment')->nullable();
            $table->string('vehicle_type', 2)->nullable(); // pour « à ajouter au stock »
            $table->foreignId('user_id')->nullable()->constrained()->nullOnDelete();
            $table->timestamps();
        });
        Schema::create('inventory_attachments', function (Blueprint $table) {
            $table->id();
            $table->foreignId('resolution_id')->constrained('inventory_resolutions')->cascadeOnDelete();
            $table->string('kind', 20)->default('other'); // repair_order, rental_contract, other
            $table->string('path');
            $table->string('name');
            $table->foreignId('user_id')->nullable()->constrained()->nullOnDelete();
            $table->timestamps();
        });
        // Listes importées au moment de la validation (OR en cours, VR chez les clients) pour proposer des correspondances.
        Schema::create('inventory_reference_lists', function (Blueprint $table) {
            $table->id();
            $table->foreignId('campaign_id')->constrained('inventory_campaigns')->cascadeOnDelete();
            $table->string('kind', 20); // repair_orders, rentals
            $table->string('filename');
            $table->json('rows');
            $table->foreignId('user_id')->nullable()->constrained()->nullOnDelete();
            $table->timestamps();
        });

        // Journal : tout ce qui change, qui l'a fait et quand.
        Schema::create('activity_logs', function (Blueprint $table) {
            $table->id();
            $table->foreignId('user_id')->nullable()->constrained()->nullOnDelete();
            $table->foreignId('garage_id')->nullable()->constrained()->nullOnDelete();
            $table->foreignId('group_id')->nullable()->constrained()->nullOnDelete();
            $table->string('action', 60)->index();
            $table->string('subject_type', 40)->nullable();
            $table->unsignedBigInteger('subject_id')->nullable();
            $table->json('data')->nullable();
            $table->timestamp('created_at')->useCurrent()->index();
            $table->index(['subject_type', 'subject_id']);
        });

        DB::table('vehicles')->update(['type' => 'VO', 'in_showroom' => true]);
    }

    public function down(): void
    {
        Schema::dropIfExists('activity_logs');
        Schema::dropIfExists('inventory_reference_lists');
        Schema::dropIfExists('inventory_attachments');
        Schema::dropIfExists('inventory_resolutions');
        Schema::dropIfExists('inventory_anomalies');
        Schema::dropIfExists('inventory_reads');
        Schema::table('inventory_plates', fn (Blueprint $t) => $t->dropColumn('kind'));
        Schema::table('inventories', function (Blueprint $t) {
            $t->dropConstrainedForeignId('campaign_id');
            $t->dropConstrainedForeignId('zone_id');
            $t->dropConstrainedForeignId('team_id');
        });
        Schema::dropIfExists('inventory_team_zones');
        Schema::dropIfExists('inventory_team_members');
        Schema::dropIfExists('inventory_teams');
        Schema::dropIfExists('inventory_expected');
        Schema::dropIfExists('inventory_imports');
        Schema::dropIfExists('inventory_campaign_garage');
        Schema::dropIfExists('inventory_campaigns');
        Schema::dropIfExists('dms_location_mappings');
        Schema::dropIfExists('inventory_zones');
        Schema::table('inventory_locations', fn (Blueprint $t) => $t->dropConstrainedForeignId('group_id'));
        Schema::table('vehicles', function (Blueprint $t) {
            $t->dropIndex(['garage_id', 'vin']);
            $t->dropColumn(['type', 'in_showroom', 'source', 'dms_dossier', 'dms_location', 'dms_data', 'dms_seen_at']);
        });
        Schema::table('invitations', fn (Blueprint $t) => $t->dropConstrainedForeignId('group_id'));
        Schema::dropIfExists('garage_user');
        Schema::table('users', function (Blueprint $t) {
            $t->dropConstrainedForeignId('group_id');
            $t->dropColumn('permissions');
        });
        Schema::table('garages', function (Blueprint $t) {
            $t->dropConstrainedForeignId('group_id');
            $t->dropColumn('module_settings');
        });
        Schema::dropIfExists('groups');
    }
};
