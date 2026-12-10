<?php

namespace Tests\Feature;

use App\Models\ActivityLog;
use App\Models\Garage;
use App\Models\User;
use App\Models\Vehicle;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

/**
 * Scénarios d'usage de bout en bout : Mending crée le groupe, le groupe règle ses garages,
 * un responsable prépare l'inventaire complet, les équipes comptent, le responsable valide.
 */
class FullInventoryTest extends TestCase
{
    use RefreshDatabase;

    private Garage $ifs;

    private Garage $stlo;

    private User $mending;

    private User $groupAdmin;

    private User $manager;

    private User $counterA;

    private User $counterB;

    private User $declarant;

    private function h(Garage $g): array
    {
        return ['X-Garage-Id' => $g->id, 'Accept' => 'application/json'];
    }

    private function setUpGroup(): int
    {
        $this->ifs = Garage::create(['name' => 'Audi Ifs', 'status' => 'pilot']);
        $this->stlo = Garage::create(['name' => 'Audi St Lo', 'status' => 'pilot']);
        $this->mending = User::create(['name' => 'Mending', 'email' => 'm@m.fr', 'password' => 'x', 'role' => 'super_admin']);

        // 1. Mending crée le groupe et y range les deux garages.
        Sanctum::actingAs($this->mending);
        $groupId = $this->postJson('/api/v1/admin/groups', ['name' => 'Groupe Normandie', 'garage_ids' => [$this->ifs->id, $this->stlo->id]])
            ->assertCreated()->json('id');
        $this->groupAdmin = User::create(['name' => 'Admin groupe', 'email' => 'g@g.fr', 'password' => 'x', 'role' => 'group_admin', 'group_id' => $groupId]);
        $this->manager = User::create(['name' => 'Responsable Ifs', 'email' => 'r@r.fr', 'password' => 'x', 'role' => 'manager', 'garage_id' => $this->ifs->id]);
        $this->counterA = User::create(['name' => 'Alice', 'email' => 'a@a.fr', 'password' => 'x', 'role' => 'counter', 'garage_id' => $this->ifs->id]);
        $this->counterB = User::create(['name' => 'Bruno', 'email' => 'b@b.fr', 'password' => 'x', 'role' => 'counter', 'garage_id' => $this->stlo->id]);
        $this->declarant = User::create(['name' => 'Denis', 'email' => 'd@d.fr', 'password' => 'x', 'role' => 'declarant', 'garage_id' => $this->ifs->id]);

        return $groupId;
    }

    public function test_reglages_du_groupe_et_droits(): void
    {
        $this->setUpGroup();

        // Par défaut : inventaire simple seulement, type VO seulement.
        Sanctum::actingAs($this->manager);
        $ctx = $this->getJson('/api/v1/context', $this->h($this->ifs))->assertOk();
        $this->assertFalse($ctx->json('settings.inventory_full'));
        $this->assertNotContains('inventory.full.manage', $ctx->json('permissions'));
        $this->postJson('/api/v1/campaigns', ['name' => 'Test'], $this->h($this->ifs))->assertForbidden();

        // Le gérant d'un garage ne règle pas le groupe.
        $this->patchJson('/api/v1/group', ['inventory_full' => true], $this->h($this->ifs))->assertForbidden();

        // 2. Le groupe ouvre l'inventaire complet et les types VN, VO, VD pour tous ses garages…
        Sanctum::actingAs($this->groupAdmin);
        $this->patchJson('/api/v1/group', ['inventory_full' => true, 'vehicle_types' => ['VN', 'VO', 'VD']], $this->h($this->ifs))->assertOk();
        // … mais pas l'inventaire simple à St Lo, réglé à la main.
        $this->patchJson("/api/v1/group/garages/{$this->stlo->id}", ['inventory_simple' => false], $this->h($this->ifs))->assertOk();
        $show = $this->getJson('/api/v1/group', $this->h($this->ifs))->assertOk();
        $stlo = collect($show->json('garages'))->firstWhere('id', $this->stlo->id);
        $this->assertFalse($stlo['settings']['inventory_simple']['value']);
        $this->assertSame('garage', $stlo['settings']['inventory_simple']['source']);
        $this->assertSame('group', $stlo['settings']['inventory_full']['source']);

        Sanctum::actingAs($this->counterB);
        $this->postJson('/api/v1/inventories', [], $this->h($this->stlo))->assertForbidden();
        Sanctum::actingAs($this->counterA);
        $this->postJson('/api/v1/inventories', [], $this->h($this->ifs))->assertCreated();
        // Une personne ne voit pas un garage auquel elle n'a pas accès.
        $this->getJson('/api/v1/vehicles', $this->h($this->stlo))->assertForbidden();

        // 3. VIN ou plaque, au moins l'un des deux ; le type doit être activé.
        Sanctum::actingAs($this->manager);
        $this->postJson('/api/v1/vehicles', ['make' => 'Audi'], $this->h($this->ifs))->assertStatus(422);
        $vn = $this->postJson('/api/v1/vehicles', ['vin' => 'WAUZZZF20RN000001', 'type' => 'VN', 'in_showroom' => false], $this->h($this->ifs))
            ->assertCreated()->assertJsonPath('type', 'VN')->assertJsonPath('in_showroom', false)->json('id');
        $this->postJson('/api/v1/vehicles', ['plate' => 'AB-123-CD', 'type' => 'VR'], $this->h($this->ifs))->assertStatus(422);
        $this->postJson('/api/v1/vehicles', ['vin' => 'wauzzzf20rn000001'], $this->h($this->ifs))->assertStatus(422)->assertJsonPath('vehicle_id', $vn);

        // Filtre : dans le stock mais pas au showroom.
        $this->postJson('/api/v1/vehicles', ['plate' => 'GX-553-WJ'], $this->h($this->ifs))->assertCreated();
        $ids = collect($this->getJson('/api/v1/vehicles?showroom=no', $this->h($this->ifs))->json('data'))->pluck('id');
        $this->assertEquals([$vn], $ids->all());

        // 4. Changer le type : droit propre à chaque personne, journalisé.
        Sanctum::actingAs($this->counterA);
        $this->postJson("/api/v1/vehicles/{$vn}/type", ['type' => 'VO'], $this->h($this->ifs))->assertForbidden();
        Sanctum::actingAs($this->manager);
        $this->patchJson("/api/v1/users/{$this->counterA->id}", ['permissions' => ['grant' => ['vehicles.change_type']]], $this->h($this->ifs))->assertOk();
        Sanctum::actingAs($this->counterA->fresh());
        $this->postJson("/api/v1/vehicles/{$vn}/type", ['type' => 'VD'], $this->h($this->ifs))->assertOk()->assertJsonPath('type', 'VD');
        $log = ActivityLog::where('action', 'vehicle.type_changed')->first();
        $this->assertSame(['from' => 'VN', 'to' => 'VD'], $log->data);
        $this->assertSame($this->counterA->id, $log->user_id);
        $this->assertTrue(ActivityLog::where('action', 'user.permissions_updated')->exists());

        // Ajout au showroom : droit vehicles.showroom (le compteur ne l'a pas).
        $this->postJson("/api/v1/vehicles/{$vn}/showroom", ['in_showroom' => true], $this->h($this->ifs))->assertForbidden();
        Sanctum::actingAs($this->manager);
        $this->postJson("/api/v1/vehicles/{$vn}/showroom", ['in_showroom' => true], $this->h($this->ifs))->assertOk()->assertJsonPath('in_showroom', true);
        $this->assertCount(3, $this->getJson("/api/v1/vehicles/{$vn}/timeline", $this->h($this->ifs))->json('activity'));
    }

    public function test_inventaire_complet_de_bout_en_bout(): void
    {
        Storage::fake('local');
        $this->setUpGroup();
        Sanctum::actingAs($this->groupAdmin);
        $this->patchJson('/api/v1/group', ['inventory_full' => true, 'vehicle_types' => ['VN', 'VO', 'VD']], $this->h($this->ifs))->assertOk();
        // Bruno (St Lo) vient aider à Ifs : le groupe lui ouvre ce garage.
        $this->putJson("/api/v1/group/users/{$this->counterB->id}/garages", ['garage_ids' => [$this->ifs->id]], $this->h($this->ifs))->assertOk();
        // Le responsable d'Ifs pilote aussi St Lo.
        $this->putJson("/api/v1/group/users/{$this->manager->id}/garages", ['garage_ids' => [$this->stlo->id]], $this->h($this->ifs))->assertOk();

        // Lieux et zones : un parc VN à Ifs, réservé aux VN.
        Sanctum::actingAs($this->manager);
        $parc = $this->postJson('/api/v1/inventory-locations', ['name' => 'Parc'], $this->h($this->ifs))->assertCreated()->json('id');
        $zoneVn = $this->postJson("/api/v1/inventory-locations/{$parc}/zones", ['name' => 'Rangée VN', 'vehicle_types' => ['VN']], $this->h($this->ifs))->assertCreated()->json('id');
        $zoneVo = $this->postJson("/api/v1/inventory-locations/{$parc}/zones", ['name' => 'Rangée VO', 'vehicle_types' => ['VO']], $this->h($this->ifs))->assertCreated()->json('id');
        // Un véhicule déjà au showroom, avec des données saisies à la main.
        $showroomCar = Vehicle::create(['garage_id' => $this->ifs->id, 'plate' => 'GX-553-WJ', 'make' => 'Audi', 'model' => 'A3 Sportback', 'type' => 'VO', 'status' => 'online', 'in_showroom' => true]);

        // 5. Préparation : un inventaire sur les deux sites.
        $c = $this->postJson('/api/v1/campaigns', ['name' => 'Inventaire fin d\'année', 'scheduled_on' => '2026-12-31', 'garage_ids' => [$this->ifs->id, $this->stlo->id]], $this->h($this->ifs))
            ->assertCreated()->assertJsonPath('status', 'draft')->json('id');

        // Import du fichier Eris Motors (Windows-1252, « ; », pied de page avec la date).
        $csv = $this->erisCsv([
            ['WAUZZZGY0RA000001', '', 'AUDI', 'A3', 'NOIR', 'IFS PARC', 'D001', 'VN'],
            ['WAUZZZGY0RA000002', '', 'AUDI', 'Q3', 'BLANC', 'IFS PARC', 'D002', 'VN'],
            ['WAUZZZGY0RA000003', '', 'AUDI', 'Q5', 'GRIS', 'SAINT-LÔ', 'D003', 'VN'],
            ['', 'GX-553-WJ', 'AUDI', 'A3', 'ROUGE', 'IFS PARC', 'D004', 'VO'],
            ['WAUZZZGY0RA000005', 'FF-100-AA', 'AUDI', 'A1', 'BLEU', 'IFS PARC', 'D005', 'VO'],
        ]);
        $preview = $this->post("/api/v1/campaigns/{$c}/imports", ['file' => UploadedFile::fake()->createWithContent('Stock.csv', $csv)], $this->h($this->ifs))
            ->assertCreated()->assertJsonPath('rows_count', 5)->assertJsonPath('stock_date', '2026-12-09');
        $this->assertCount(2, $preview->json('unmapped'));
        $imp = $preview->json('id');
        // Le responsable indique à quel garage correspond chaque « Lieu » du DMS.
        $applied = $this->postJson("/api/v1/campaigns/{$c}/imports/{$imp}/apply", ['mappings' => [
            ['label' => 'IFS PARC', 'garage_id' => $this->ifs->id, 'location_id' => $parc],
            ['label' => 'SAINT-LÔ', 'garage_id' => $this->stlo->id],
        ]], $this->h($this->ifs))->assertOk();
        $this->assertSame(4, $applied->json('stats.created'));
        $this->assertSame(1, $applied->json('stats.updated'));
        // La fiche showroom garde son modèle, reçoit le dossier DMS, reste au showroom.
        $showroomCar->refresh();
        $this->assertSame('A3 Sportback', $showroomCar->model);
        $this->assertSame('D004', $showroomCar->dms_dossier);
        $this->assertTrue($showroomCar->in_showroom);
        // Les véhicules créés par l'import ne sont pas au showroom.
        $this->assertFalse(Vehicle::where('vin', 'WAUZZZGY0RA000001')->first()->in_showroom);
        $this->assertSame($this->stlo->id, Vehicle::where('vin', 'WAUZZZGY0RA000003')->first()->garage_id);

        // Personnes proposées pour les équipes : celles qui peuvent compter dans un garage de l'inventaire.
        $setup = $this->getJson("/api/v1/campaigns/{$c}/setup", $this->h($this->ifs))->assertOk();
        $bruno = collect($setup->json('people'))->firstWhere('id', $this->counterB->id);
        $this->assertEqualsCanonicalizing([$this->ifs->id, $this->stlo->id], $bruno['garage_ids']);
        $this->assertCount(1, $setup->json("locations.{$this->ifs->id}"));

        // Équipes : Alice + Bruno sur les zones d'Ifs, Bruno seul sur St Lo.
        $this->postJson("/api/v1/campaigns/{$c}/start", [], $this->h($this->ifs))->assertStatus(422); // pas d'équipe
        $this->postJson("/api/v1/campaigns/{$c}/teams", ['name' => 'Équipe 1', 'member_ids' => [$this->declarant->id], 'assignments' => [['garage_id' => $this->stlo->id]]], $this->h($this->ifs))
            ->assertStatus(422); // Denis n'a pas accès à St Lo
        $t1 = $this->postJson("/api/v1/campaigns/{$c}/teams", ['name' => 'Équipe 1', 'member_ids' => [$this->counterA->id, $this->counterB->id], 'assignments' => [
            ['garage_id' => $this->ifs->id, 'zone_id' => $zoneVn], ['garage_id' => $this->ifs->id, 'zone_id' => $zoneVo],
        ]], $this->h($this->ifs))->assertCreated()->json('id');
        $this->postJson("/api/v1/campaigns/{$c}/teams", ['name' => 'Équipe St Lo', 'member_ids' => [$this->counterB->id], 'assignments' => [['garage_id' => $this->stlo->id]]], $this->h($this->ifs))->assertCreated();

        // Avant l'ouverture, personne ne peut compter.
        Sanctum::actingAs($this->counterA);
        $this->postJson('/api/v1/inventories', ['campaign_id' => $c, 'zone_id' => $zoneVn], $this->h($this->ifs))->assertStatus(422);
        Sanctum::actingAs($this->manager);
        $this->postJson("/api/v1/campaigns/{$c}/start", [], $this->h($this->ifs))->assertOk()->assertJsonPath('status', 'counting')->assertJsonPath('expected_count', 5);

        // 6. Comptage. Alice voit ses zones dans l'appli.
        Sanctum::actingAs($this->counterA);
        $mine = $this->getJson('/api/v1/campaigns/mine', $this->h($this->ifs))->assertOk();
        $this->assertCount(2, $mine->json('data.0.assignments'));
        $this->getJson('/api/v1/campaigns', $this->h($this->ifs))->assertForbidden(); // pas de droit de validation
        $tourVn = $this->postJson('/api/v1/inventories', ['campaign_id' => $c, 'zone_id' => $zoneVn], $this->h($this->ifs))->assertCreated()->assertJsonPath('team_id', $t1)->json('id');
        // VIN lus dans la rangée VN ; le n°2 est mal rangé (dans la rangée VO, voir plus bas).
        $this->postJson("/api/v1/inventories/{$tourVn}/reads", ['device' => 'iPhone Alice', 'plates' => [
            ['vin' => 'WAUZZZGY0RA000001', 'at' => '2026-12-31T08:00:00Z'],
            ['vin' => 'WAUZZZGY0RA000005', 'plate' => 'FF-100-AA', 'at' => '2026-12-31T08:01:00Z'], // un VO dans la rangée VN…
            ['plate' => 'ZZ-999-ZZ', 'seen' => 3, 'at' => '2026-12-31T08:02:00Z'], // véhicule inconnu, lecture nette
        ]], $this->h($this->ifs))->assertOk();
        $tourVo = $this->postJson('/api/v1/inventories', ['campaign_id' => $c, 'zone_id' => $zoneVo], $this->h($this->ifs))->assertCreated()->json('id');
        $this->postJson("/api/v1/inventories/{$tourVo}/reads", ['plates' => [
            ['plate' => 'GX-553-WJ', 'seen' => 2, 'at' => '2026-12-31T08:10:00Z'],
            ['vin' => 'WAUZZZGY0RA000002', 'at' => '2026-12-31T08:11:00Z'], // VN dans la rangée VO
            // … le VO n°5 est relu plus tard dans la bonne rangée : la dernière lecture fait foi.
            ['vin' => 'WAUZZZGY0RA000005', 'at' => '2026-12-31T08:12:00Z'],
        ]], $this->h($this->ifs))->assertOk();

        // Bruno compte à St Lo : le Q5 n'y est pas (il est à Ifs, lu par Alice plus tard).
        Sanctum::actingAs($this->counterB->fresh());
        $tourStlo = $this->postJson('/api/v1/inventories', ['campaign_id' => $c], $this->h($this->stlo))->assertCreated()->json('id');
        $this->postJson("/api/v1/inventories/{$tourStlo}/finish", [], $this->h($this->stlo))->assertOk();
        Sanctum::actingAs($this->counterA);
        $this->postJson("/api/v1/inventories/{$tourVo}/reads", ['plates' => [['vin' => 'WAUZZZGY0RA000003', 'at' => '2026-12-31T08:20:00Z']]], $this->h($this->ifs))->assertOk();

        // Suivi en direct par le responsable.
        Sanctum::actingAs($this->manager);
        $p = $this->getJson("/api/v1/campaigns/{$c}/progress", $this->h($this->ifs))->assertOk();
        $this->assertSame(5, $p->json('expected'));
        $this->assertSame(5, $p->json('seen'));
        $this->assertSame(1, collect($p->json('garages'))->firstWhere('id', $this->stlo->id)['seen_elsewhere']);

        // 7. Clôture : les anomalies sont relevées.
        $closed = $this->postJson("/api/v1/campaigns/{$c}/close", [], $this->h($this->ifs))->assertOk()->assertJsonPath('status', 'validating');
        $an = collect($this->getJson("/api/v1/campaigns/{$c}/anomalies", $this->h($this->ifs))->assertOk()->json('data'));
        $kinds = $an->pluck('kind')->sort()->values()->all();
        $this->assertSame(['not_in_stock', 'other_site', 'wrong_zone'], $kinds, json_encode($an->map(fn ($a) => [$a['kind'], $a['identifier'], $a['vehicle']])));
        $this->assertSame('ZZ-999-ZZ', $an->firstWhere('kind', 'not_in_stock')['identifier']);
        $this->assertSame('WAUZZZGY0RA000002', $an->firstWhere('kind', 'wrong_zone')['vehicle']['vin']);
        $this->assertSame('WAUZZZGY0RA000003', $an->firstWhere('kind', 'other_site')['vehicle']['vin']);

        // Lecture arrivée après la clôture (téléphone resté hors réseau) : acceptée, marquée en retard, anomalies recalculées.
        Sanctum::actingAs($this->counterA);
        $this->postJson("/api/v1/inventories/{$tourVo}/reads", ['plates' => [['vin' => 'WAUZZZGY0RA000002', 'at' => now()->toIso8601String()]]], $this->h($this->ifs))->assertOk();
        // Un compteur ne signale pas les anomalies.
        $this->putJson("/api/v1/campaigns/{$c}/anomalies/1/resolution", ['outcome' => 'accepted'], $this->h($this->ifs))->assertForbidden();

        // 8. Validation par Denis (droit de signaler) puis par le responsable.
        Sanctum::actingAs($this->declarant);
        $an = collect($this->getJson("/api/v1/campaigns/{$c}/anomalies", $this->h($this->ifs))->json('data'));
        $this->assertTrue(\App\Models\InventoryRead::where('late', true)->exists());
        $other = $an->firstWhere('kind', 'other_site');
        $this->putJson("/api/v1/campaigns/{$c}/anomalies/{$other['id']}/resolution", ['outcome' => 'repair_order'], $this->h($this->ifs))->assertStatus(422); // motif hors liste
        $this->putJson("/api/v1/campaigns/{$c}/anomalies/{$other['id']}/resolution", ['outcome' => 'transfer_confirmed', 'comment' => 'Transfert pour préparation'], $this->h($this->ifs))
            ->assertOk()->assertJsonPath('resolution.outcome', 'transfer_confirmed');
        $this->post("/api/v1/campaigns/{$c}/anomalies/{$other['id']}/attachments", ['file' => UploadedFile::fake()->create('bon.pdf', 20, 'application/pdf'), 'kind' => 'other'], $this->h($this->ifs))
            ->assertOk()->assertJsonCount(1, 'resolution.attachments');
        $wrong = $an->firstWhere('kind', 'wrong_zone');
        $unknown = $an->firstWhere('kind', 'not_in_stock');
        $this->putJson("/api/v1/campaigns/{$c}/anomalies/{$unknown['id']}/resolution", ['outcome' => 'add_to_stock'], $this->h($this->ifs))->assertStatus(422); // type manquant
        $this->putJson("/api/v1/campaigns/{$c}/anomalies/{$unknown['id']}/resolution", ['outcome' => 'add_to_stock', 'vehicle_type' => 'VO'], $this->h($this->ifs))->assertOk();
        // Le déclarant ne valide pas.
        $this->postJson("/api/v1/campaigns/{$c}/validate", [], $this->h($this->ifs))->assertForbidden();

        Sanctum::actingAs($this->manager);
        $this->postJson("/api/v1/campaigns/{$c}/validate", [], $this->h($this->ifs))->assertStatus(422); // une anomalie reste ouverte
        $this->postJson("/api/v1/campaigns/{$c}/validate", ['with_reserves' => true], $this->h($this->ifs))->assertStatus(422); // réserves non décrites
        $this->putJson("/api/v1/campaigns/{$c}/anomalies/{$wrong['id']}/resolution", ['outcome' => 'moved'], $this->h($this->ifs))->assertOk();
        $v = $this->postJson("/api/v1/campaigns/{$c}/validate", [], $this->h($this->ifs))->assertOk()->assertJsonPath('status', 'validated');
        $this->assertSame('Responsable Ifs', $v->json('validated_by'));
        $this->assertSame(0, $v->json('totals.unresolved'));
        // Le véhicule inconnu est ajouté au stock, hors showroom.
        $added = Vehicle::where('plate', 'ZZ-999-ZZ')->first();
        $this->assertNotNull($added);
        $this->assertFalse($added->in_showroom);
        $this->assertSame('stock', $added->status);

        // Verrouillé : plus de lecture, plus de signalement.
        $this->putJson("/api/v1/campaigns/{$c}/anomalies/{$wrong['id']}/resolution", ['outcome' => 'accepted'], $this->h($this->ifs))->assertStatus(422);
        Sanctum::actingAs($this->counterA);
        $this->postJson("/api/v1/inventories/{$tourVo}/reads", ['plates' => [['plate' => 'AA-111-AA']]], $this->h($this->ifs))->assertStatus(422);

        // 9. Exports.
        Sanctum::actingAs($this->manager);
        $x = $this->get("/api/v1/campaigns/{$c}/export", $this->h($this->ifs))->assertOk();
        $this->assertStringStartsWith('PK', $x->getContent());
        $pdf = $this->get("/api/v1/campaigns/{$c}/pv", $this->h($this->ifs))->assertOk();
        $this->assertStringStartsWith('%PDF', $pdf->getContent());
        // Tout est journalisé.
        foreach (['campaign.created', 'campaign.import_applied', 'campaign.counting_started', 'campaign.counting_closed', 'campaign.resolution_saved', 'campaign.validated', 'inventory.reads'] as $action) {
            $this->assertTrue(ActivityLog::where('action', $action)->exists(), $action);
        }
    }

    public function test_anomalies_manquant_et_discordance_et_liste_d_or(): void
    {
        $this->setUpGroup();
        Sanctum::actingAs($this->groupAdmin);
        $this->patchJson('/api/v1/group', ['inventory_full' => true, 'vehicle_types' => ['VN', 'VO']], $this->h($this->ifs))->assertOk();
        $a = Vehicle::create(['garage_id' => $this->ifs->id, 'vin' => 'WAUZZZGY0RA000011', 'plate' => 'AA-001-AA', 'type' => 'VO', 'status' => 'stock', 'in_showroom' => false]);
        $b = Vehicle::create(['garage_id' => $this->ifs->id, 'vin' => 'WAUZZZGY0RA000012', 'plate' => 'AA-002-AA', 'type' => 'VO', 'status' => 'stock', 'in_showroom' => false]);
        Vehicle::create(['garage_id' => $this->ifs->id, 'vin' => 'WAUZZZGY0RA000013', 'type' => 'VN', 'status' => 'stock', 'in_showroom' => false]);

        Sanctum::actingAs($this->manager);
        $c = $this->postJson('/api/v1/campaigns', ['name' => 'Sans import'], $this->h($this->ifs))->assertCreated()->json('id');
        $this->postJson("/api/v1/campaigns/{$c}/teams", ['name' => 'Équipe', 'member_ids' => [$this->counterA->id]], $this->h($this->ifs))->assertCreated();
        // Sans fichier, le stock attendu est celui des véhicules connus.
        $this->postJson("/api/v1/campaigns/{$c}/start", [], $this->h($this->ifs))->assertOk()->assertJsonPath('expected_count', 3);

        Sanctum::actingAs($this->counterA);
        $tour = $this->postJson('/api/v1/inventories', ['campaign_id' => $c], $this->h($this->ifs))->assertCreated()->json('id');
        // VIN de A lu avec la plaque de B : discordance.
        $this->postJson("/api/v1/inventories/{$tour}/reads", ['plates' => [['vin' => 'WAUZZZGY0RA000011', 'plate' => 'AA-002-AA']]], $this->h($this->ifs))->assertOk();

        Sanctum::actingAs($this->manager);
        $this->postJson("/api/v1/campaigns/{$c}/close", [], $this->h($this->ifs))->assertOk();
        $an = collect($this->getJson("/api/v1/campaigns/{$c}/anomalies", $this->h($this->ifs))->json('data'));
        $this->assertTrue($an->contains(fn ($x) => $x['kind'] === 'id_mismatch' && $x['identifier'] === 'WAUZZZGY0RA000011'));
        $missing = $an->where('kind', 'missing');
        $this->assertCount(1, $missing); // le VN n°13 (B a été vu par sa plaque)
        // Liste des OR en cours : propose « OR en cours » pour le manquant.
        $or = "N° OR;VIN;Immat\r\nOR-4521;WAUZZZGY0RA000013;\r\n";
        $s = $this->post("/api/v1/campaigns/{$c}/references", ['kind' => 'repair_orders', 'file' => UploadedFile::fake()->createWithContent('or.csv', $or)], $this->h($this->ifs))->assertOk();
        $this->assertSame('OR-4521', $s->json('suggestions.0.reference'));
        $this->assertSame('repair_order', $s->json('suggestions.0.outcome'));
        // Signalement en lot.
        $ids = $an->pluck('id')->all();
        $this->postJson("/api/v1/campaigns/{$c}/anomalies/bulk", ['ids' => $ids, 'outcome' => 'read_error'], $this->h($this->ifs))->assertStatus(422); // motif pas commun
        $this->postJson("/api/v1/campaigns/{$c}/anomalies/bulk", ['ids' => [$missing->first()['id']], 'outcome' => 'repair_order', 'reference' => 'OR-4521'], $this->h($this->ifs))->assertOk()->assertJsonPath('updated', 1);
        // Rouvrir le comptage reste possible avant validation ; les signalements sont gardés.
        $this->postJson("/api/v1/campaigns/{$c}/reopen", [], $this->h($this->ifs))->assertOk()->assertJsonPath('status', 'counting');
        $this->postJson("/api/v1/campaigns/{$c}/close", [], $this->h($this->ifs))->assertOk();
        $after = collect($this->getJson("/api/v1/campaigns/{$c}/anomalies?state=resolved", $this->h($this->ifs))->json('data'));
        $this->assertSame('OR-4521', $after->first()['resolution']['reference']);
        $this->postJson("/api/v1/campaigns/{$c}/validate", ['with_reserves' => true, 'reserves' => 'Discordance plaque/VIN à vérifier en atelier.'], $this->h($this->ifs))
            ->assertOk()->assertJsonPath('with_reserves', true);
    }

    /** Fichier au format Eris Motors : en-têtes réels, Windows-1252, pied de page « Déversement stock … au JJ/MM/AAAA ». */
    private function erisCsv(array $rows): string
    {
        $head = 'Lieu;Dossier;Marque;Modèle;Couleur;Immatriculation;Chassis;Vn-Vo';
        $lines = [$head];
        foreach ($rows as [$vin, $plate, $make, $model, $color, $loc, $dossier, $vnvo]) {
            $lines[] = implode(';', [$loc, $dossier, $make, $model, $color, $plate, $vin, $vnvo]);
        }
        $lines[] = 'Déversement stock VX Tous lieux Toutes marques au 09/12/2026';

        return mb_convert_encoding(implode("\r\n", $lines)."\r\n", 'Windows-1252', 'UTF-8');
    }

    public function test_creer_une_personne_et_un_lieu_pendant_la_preparation(): void
    {
        $this->setUpGroup();
        Sanctum::actingAs($this->groupAdmin);
        $this->patchJson('/api/v1/group', ['inventory_full' => true, 'vehicle_types' => ['VN', 'VO']], $this->h($this->ifs))->assertOk();
        Sanctum::actingAs($this->manager);
        $c = $this->postJson('/api/v1/campaigns', ['name' => 'Préparation'], $this->h($this->ifs))->assertCreated()->json('id');

        // Un compteur pas encore inscrit : compte créé tout de suite, sans adresse, avec un lien d'activation.
        $this->postJson("/api/v1/campaigns/{$c}/people", ['name' => 'Gaston', 'role' => 'manager', 'garage_id' => $this->ifs->id], $this->h($this->ifs))->assertStatus(422); // pas de gérant
        $this->postJson("/api/v1/campaigns/{$c}/people", ['name' => 'Gaston', 'role' => 'counter', 'garage_id' => $this->stlo->id], $this->h($this->ifs))->assertStatus(422); // garage hors inventaire
        $r = $this->postJson("/api/v1/campaigns/{$c}/people", ['name' => 'Gaston', 'role' => 'counter', 'garage_id' => $this->ifs->id], $this->h($this->ifs))->assertCreated();
        $gid = $r->json('person.id');
        $link = $r->json('invitation.link');
        $this->assertNotEmpty($link);
        $person = collect($this->getJson("/api/v1/campaigns/{$c}/setup", $this->h($this->ifs))->json('people'))->firstWhere('id', $gid);
        $this->assertTrue($person['pending']);

        // Un nouveau lieu avec une zone réservée aux VN, utilisable aussitôt dans une équipe.
        $this->postJson("/api/v1/campaigns/{$c}/locations", ['garage_id' => $this->ifs->id, 'name' => ''], $this->h($this->ifs))->assertStatus(422);
        $loc = $this->postJson("/api/v1/campaigns/{$c}/locations", ['garage_id' => $this->ifs->id, 'name' => 'Parking du haut', 'zones' => [['name' => 'Rangée A', 'vehicle_types' => ['VN']], ['name' => 'Rangée B']]], $this->h($this->ifs))
            ->assertCreated()->assertJsonCount(2, 'zones');
        $this->postJson("/api/v1/campaigns/{$c}/locations", ['garage_id' => $this->ifs->id, 'name' => 'Parking du haut'], $this->h($this->ifs))->assertStatus(422); // doublon
        $zoneA = $loc->json('zones.0.id');
        $this->postJson("/api/v1/campaigns/{$c}/teams", ['name' => 'Équipe 1', 'member_ids' => [$gid], 'assignments' => [['garage_id' => $this->ifs->id, 'zone_id' => $zoneA]]], $this->h($this->ifs))->assertCreated();

        // Gaston active son compte avec le lien : même compte, il se connecte et voit sa zone.
        $token = basename($link);
        auth()->forgetGuards();
        $this->postJson("/api/v1/invitations/{$token}/accept", ['name' => 'Gaston Lefèvre', 'email' => 'gaston@ifs.fr', 'password' => 'motdepasse1'])->assertCreated()->assertJsonPath('user.id', $gid);
        $this->assertSame(1, User::where('email', 'gaston@ifs.fr')->count());
        $this->postJson('/api/v1/auth/login', ['email' => 'gaston@ifs.fr', 'password' => 'motdepasse1'])->assertOk();
        $this->postJson("/api/v1/invitations/{$token}/accept", ['name' => 'X', 'email' => 'x@x.fr', 'password' => 'motdepasse1'])->assertStatus(410);
        Sanctum::actingAs(User::find($gid));
        $this->postJson("/api/v1/campaigns/{$c}/start", [], $this->h($this->ifs))->assertForbidden(); // un compteur n'ouvre pas le comptage
        $this->assertTrue(ActivityLog::where('action', 'user.created')->exists());
    }
    public function test_types_de_vehicules_d_un_lieu_repris_par_ses_zones(): void
    {
        Storage::fake('local');
        $this->setUpGroup();
        Sanctum::actingAs($this->groupAdmin);
        $this->patchJson('/api/v1/group', ['inventory_full' => true, 'vehicle_types' => ['VN', 'VO', 'VD']], $this->h($this->ifs))->assertOk();
        Sanctum::actingAs($this->manager);

        // Un parc réservé aux VO : ses zones sans type reprennent VO, une zone VN est refusée.
        $parc = $this->postJson('/api/v1/inventory-locations', ['name' => 'Parc VO', 'vehicle_types' => ['VO']], $this->h($this->ifs))
            ->assertCreated()->assertJsonPath('vehicle_types', ['VO'])->json('id');
        $this->postJson("/api/v1/inventory-locations/{$parc}/zones", ['name' => 'Rangée 1'], $this->h($this->ifs))
            ->assertCreated()->assertJsonPath('vehicle_types', [])->assertJsonPath('effective_types', ['VO']);
        $this->postJson("/api/v1/inventory-locations/{$parc}/zones", ['name' => 'Rangée VN', 'vehicle_types' => ['VN']], $this->h($this->ifs))->assertStatus(422);

        // Un lieu VN + VO avec une zone VN : si le lieu passe à VO seul, la zone reprend les types du lieu.
        $mixte = $this->postJson('/api/v1/inventory-locations', ['name' => 'Cour', 'vehicle_types' => ['VO', 'VN']], $this->h($this->ifs))
            ->assertCreated()->assertJsonPath('vehicle_types', ['VN', 'VO'])->json('id');
        $z = $this->postJson("/api/v1/inventory-locations/{$mixte}/zones", ['name' => 'Fond', 'vehicle_types' => ['VN']], $this->h($this->ifs))->assertCreated()->json('id');
        $this->patchJson("/api/v1/inventory-locations/{$mixte}", ['name' => 'Cour', 'vehicle_types' => ['VO']], $this->h($this->ifs))
            ->assertOk()->assertJsonPath('zones.0.vehicle_types', [])->assertJsonPath('zones.0.effective_types', ['VO']);
        $this->assertNull(\App\Models\InventoryZone::find($z)->vehicle_types);

        // Création d'un lieu depuis l'inventaire : mêmes règles.
        $c = $this->postJson('/api/v1/campaigns', ['name' => 'Inventaire VO', 'garage_ids' => [$this->ifs->id]], $this->h($this->ifs))->assertCreated()->json('id');
        $this->postJson("/api/v1/campaigns/{$c}/locations", ['garage_id' => $this->ifs->id, 'name' => 'Atelier', 'vehicle_types' => ['VD'], 'zones' => [['name' => 'Pont', 'vehicle_types' => ['VN']]]], $this->h($this->ifs))->assertStatus(422);
        $this->postJson("/api/v1/campaigns/{$c}/locations", ['garage_id' => $this->ifs->id, 'name' => 'Atelier', 'vehicle_types' => ['VD'], 'zones' => [['name' => 'Pont']]], $this->h($this->ifs))
            ->assertCreated()->assertJsonPath('vehicle_types', ['VD'])->assertJsonPath('zones.0.effective_types', ['VD']);

        // Comptage du parc entier : seul le VO est attendu, le VN lu sur le parc VO est mal rangé.
        $csv = $this->erisCsv([
            ['WAUZZZGY0RA000011', '', 'AUDI', 'A3', 'NOIR', 'IFS PARC', 'D011', 'VO'],
            ['WAUZZZGY0RA000012', '', 'AUDI', 'Q3', 'BLANC', 'IFS PARC', 'D012', 'VN'],
        ]);
        $imp = $this->post("/api/v1/campaigns/{$c}/imports", ['file' => UploadedFile::fake()->createWithContent('Stock.csv', $csv)], $this->h($this->ifs))->assertCreated()->json('id');
        $this->postJson("/api/v1/campaigns/{$c}/imports/{$imp}/apply", ['mappings' => [['label' => 'IFS PARC', 'garage_id' => $this->ifs->id, 'location_id' => $parc]]], $this->h($this->ifs))->assertOk();
        $team = $this->postJson("/api/v1/campaigns/{$c}/teams", ['name' => 'Parc', 'member_ids' => [$this->counterA->id], 'assignments' => [['garage_id' => $this->ifs->id, 'location_id' => $parc]]], $this->h($this->ifs))
            ->assertCreated();
        $this->assertSame(['VO'], $team->json('assignments.0.vehicle_types'));
        $this->postJson("/api/v1/campaigns/{$c}/start", [], $this->h($this->ifs))->assertOk();

        Sanctum::actingAs($this->counterA);
        $tour = $this->postJson('/api/v1/inventories', ['campaign_id' => $c, 'location_id' => $parc], $this->h($this->ifs))->assertCreated();
        $this->assertSame(1, $tour->json('missing')); // seul le VO est attendu sur le parc VO
        $tid = $tour->json('id');
        $this->postJson("/api/v1/inventories/{$tid}/reads", ['plates' => [
            ['vin' => 'WAUZZZGY0RA000011', 'at' => '2026-12-31T08:00:00Z'],
            ['vin' => 'WAUZZZGY0RA000012', 'at' => '2026-12-31T08:01:00Z'],
        ]], $this->h($this->ifs))->assertOk();
        $wrong = collect($this->getJson("/api/v1/inventories/{$tid}", $this->h($this->ifs))->json('found_list'))->firstWhere('wrong_zone', true);
        $this->assertNotNull($wrong);

        Sanctum::actingAs($this->manager);
        $this->postJson("/api/v1/campaigns/{$c}/close", [], $this->h($this->ifs))->assertOk();
        $an = collect($this->getJson("/api/v1/campaigns/{$c}/anomalies", $this->h($this->ifs))->json('data'));
        $w = $an->firstWhere('kind', 'wrong_zone');
        $this->assertNotNull($w, json_encode($an));
        $this->assertSame('WAUZZZGY0RA000012', $w['vehicle']['vin']);
        $this->assertSame(['VO'], $w['details']['zone_types']);
    }
    public function test_ouvrir_un_garage_a_une_personne_depuis_la_preparation(): void
    {
        $this->setUpGroup();
        Sanctum::actingAs($this->groupAdmin);
        $this->patchJson('/api/v1/group', ['inventory_full' => true, 'vehicle_types' => ['VN', 'VO']], $this->h($this->ifs))->assertOk();
        $c = $this->postJson('/api/v1/campaigns', ['name' => 'Ifs et St Lo', 'garage_ids' => [$this->ifs->id, $this->stlo->id]], $this->h($this->ifs))->assertCreated()->json('id');

        // Bruno (St Lo) n'a pas accès à Ifs : il est proposé, avec Ifs ouvrable.
        $setup = $this->getJson("/api/v1/campaigns/{$c}/setup", $this->h($this->ifs))->assertOk()->assertJsonPath('can_grant_access', true);
        $bruno = collect($setup->json('people'))->firstWhere('id', $this->counterB->id);
        $this->assertSame([$this->stlo->id], $bruno['garage_ids']);
        $this->assertSame([$this->ifs->id], $bruno['grantable_ids']);
        $this->postJson("/api/v1/campaigns/{$c}/teams", ['name' => 'Ifs', 'member_ids' => [$this->counterB->id], 'assignments' => [['garage_id' => $this->ifs->id]]], $this->h($this->ifs))->assertStatus(422);

        // Le responsable d'Ifs ne peut pas ouvrir un garage ; l'administrateur du groupe, si.
        Sanctum::actingAs($this->manager);
        $this->assertFalse($this->getJson("/api/v1/campaigns/{$c}/setup", $this->h($this->ifs))->json('can_grant_access'));
        $this->postJson("/api/v1/campaigns/{$c}/people/{$this->counterB->id}/garages", ['garage_id' => $this->ifs->id], $this->h($this->ifs))->assertForbidden();
        Sanctum::actingAs($this->groupAdmin);
        $this->postJson("/api/v1/campaigns/{$c}/people/{$this->counterB->id}/garages", ['garage_id' => $this->ifs->id], $this->h($this->ifs))
            ->assertOk()->assertJsonPath('grantable_ids', [])->assertJsonCount(2, 'garage_ids');
        $this->postJson("/api/v1/campaigns/{$c}/teams", ['name' => 'Ifs', 'member_ids' => [$this->counterB->id], 'assignments' => [['garage_id' => $this->ifs->id]]], $this->h($this->ifs))->assertCreated();
        $this->assertTrue(ActivityLog::where('action', 'user.access_updated')->exists());
    }
    public function test_remarque_sur_un_vehicule_pendant_le_comptage(): void
    {
        Storage::fake('local');
        $this->setUpGroup();
        Sanctum::actingAs($this->groupAdmin);
        $this->patchJson('/api/v1/group', ['inventory_full' => true, 'vehicle_types' => ['VN', 'VO']], $this->h($this->ifs))->assertOk();
        Sanctum::actingAs($this->manager);
        $c = $this->postJson('/api/v1/campaigns', ['name' => 'Remarques', 'garage_ids' => [$this->ifs->id]], $this->h($this->ifs))->assertCreated()->json('id');
        $car = Vehicle::create(['garage_id' => $this->ifs->id, 'plate' => 'AB-123-CD', 'make' => 'Audi', 'model' => 'A3', 'type' => 'VO', 'status' => 'stock']);
        $this->postJson("/api/v1/campaigns/{$c}/teams", ['name' => 'Ifs', 'member_ids' => [$this->counterA->id], 'assignments' => [['garage_id' => $this->ifs->id]]], $this->h($this->ifs))->assertCreated();
        $this->postJson("/api/v1/campaigns/{$c}/start", [], $this->h($this->ifs))->assertOk();

        Sanctum::actingAs($this->counterA);
        $tour = $this->postJson('/api/v1/inventories', ['campaign_id' => $c], $this->h($this->ifs))->assertCreated()->json('id');
        $this->postJson("/api/v1/inventories/{$tour}/reads", ['plates' => [['plate' => 'AB-123-CD', 'seen' => 3]]], $this->h($this->ifs))->assertOk();

        // Rien de choisi ni d'écrit : refusé. Choix inconnu : refusé.
        $this->post("/api/v1/inventories/{$tour}/remarks", ['uid' => 'r0', 'identifier' => 'AB-123-CD'], $this->h($this->ifs) + ['Accept' => 'application/json'])->assertStatus(422);
        $this->post("/api/v1/inventories/{$tour}/remarks", ['uid' => 'r0', 'identifier' => 'AB-123-CD', 'tags' => ['rayure']], $this->h($this->ifs) + ['Accept' => 'application/json'])->assertStatus(422);
        // Pare-brise cassé et pneu crevé, avec une photo : rattaché à la voiture lue.
        $r = $this->post("/api/v1/inventories/{$tour}/remarks", [
            'uid' => 'r1', 'identifier' => 'ab123cd', 'tags' => ['windshield', 'tire'], 'text' => 'Impact côté conducteur',
            'file' => UploadedFile::fake()->image('p.jpg', 800, 600),
        ], $this->h($this->ifs) + ['Accept' => 'application/json'])->assertCreated();
        $this->assertSame($car->id, $r->json('vehicle.id'));
        $this->assertSame(['Pare-brise cassé', 'Pneu crevé'], array_column($r->json('tags'), 'label'));
        $this->assertNotNull($r->json('photo_url'));
        // Même envoi répété (réseau coupé) : pas de doublon.
        $this->post("/api/v1/inventories/{$tour}/remarks", ['uid' => 'r1', 'identifier' => 'AB-123-CD', 'tags' => ['tire']], $this->h($this->ifs) + ['Accept' => 'application/json'])->assertOk();
        // Véhicule inconnu : la remarque est gardée avec le numéro lu.
        $this->post("/api/v1/inventories/{$tour}/remarks", ['uid' => 'r2', 'identifier' => 'ZZ-999-ZZ', 'text' => 'Clés dans le véhicule'], $this->h($this->ifs) + ['Accept' => 'application/json'])
            ->assertCreated()->assertJsonPath('vehicle', null)->assertJsonPath('identifier', 'ZZ-999-ZZ');
        $this->assertCount(2, $this->getJson("/api/v1/inventories/{$tour}", $this->h($this->ifs))->json('remarks'));

        // Le responsable les retrouve dans l'inventaire, filtrables, et sur la fiche du véhicule.
        Sanctum::actingAs($this->manager);
        $this->assertCount(2, $this->getJson("/api/v1/campaigns/{$c}/remarks", $this->h($this->ifs))->assertOk()->json('data'));
        $this->assertCount(1, $this->getJson("/api/v1/campaigns/{$c}/remarks?tag=windshield", $this->h($this->ifs))->json('data'));
        $this->assertSame(2, $this->getJson("/api/v1/campaigns/{$c}", $this->h($this->ifs))->json('remarks_count'));
        $v = $this->getJson("/api/v1/vehicles/{$car->id}", $this->h($this->ifs))->assertOk();
        $this->assertSame('Impact côté conducteur', $v->json('remarks.0.text'));
        $this->get("/api/v1/campaigns/{$c}/export", $this->h($this->ifs))->assertOk();
    }
}
