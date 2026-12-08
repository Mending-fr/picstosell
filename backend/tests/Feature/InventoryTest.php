<?php

namespace Tests\Feature;

use App\Models\Garage;
use App\Models\User;
use App\Services\Vehicle\PlateReader;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

class InventoryTest extends TestCase
{
    use RefreshDatabase;

    private function jpeg(): UploadedFile
    {
        $img = imagecreatetruecolor(800, 600);
        ob_start();
        imagejpeg($img);

        return UploadedFile::fake()->createWithContent('f.jpg', ob_get_clean());
    }

    /** Le lecteur de plaques renvoie, image après image, les lectures prévues. */
    private function fakeReader(array $sequence): void
    {
        $this->app->instance(PlateReader::class, new class($sequence) extends PlateReader
        {
            public function __construct(private array $seq) {}

            public function read(string $jpegBytes): array
            {
                return array_shift($this->seq) ?? [];
            }
        });
    }

    public function test_normalisation_et_lectures_proches(): void
    {
        $this->assertSame('GX-553-WJ', PlateReader::normalize('gx 553 wj'));
        $this->assertSame('1234 AB 50', PlateReader::normalize('1234-AB-50'));
        $this->assertNull(PlateReader::normalize('RENAULT'));
        $this->assertTrue(PlateReader::similar('GX-553-WJ', 'GX-SS3-WJ'));
        $this->assertTrue(PlateReader::similar('AB-123-CD', 'AB-128-CD'));
        $this->assertFalse(PlateReader::similar('AB-123-CD', 'AB-456-CD'));
    }

    public function test_un_tour_du_parc_donne_les_trois_listes(): void
    {
        Storage::fake('local');
        $g = Garage::create(['name' => 'Valognes', 'status' => 'pilot']);
        $staff = User::create(['name' => 'Paul', 'email' => 'p@a.fr', 'password' => 'x', 'role' => 'photographer', 'garage_id' => $g->id]);
        $clio = $g->vehicles()->create(['plate' => 'GX-553-WJ', 'make' => 'Renault', 'model' => 'Clio', 'status' => 'online']);
        $zoe = $g->vehicles()->create(['plate' => 'CL-772-ZE', 'make' => 'Renault', 'model' => 'Zoe', 'status' => 'to_photograph']);
        $g->vehicles()->create(['plate' => 'AA-111-AA', 'make' => 'Peugeot', 'model' => '208', 'status' => 'sold']);
        Sanctum::actingAs($staff);
        $h = ['X-Garage-Id' => $g->id, 'Accept' => 'application/json'];

        $this->fakeReader([
            [['plate' => 'GX-553-WJ', 'confidence' => 'high']],
            [['plate' => 'GX-5S3-WJ', 'confidence' => 'low'], ['plate' => 'FT-208-AZ', 'confidence' => 'high']],
            [['plate' => 'ZZ-999-ZZ', 'confidence' => 'low']],
        ]);
        $id = $this->postJson('/api/v1/inventories', [], $h)->assertCreated()->assertJsonPath('status', 'running')->json('id');
        foreach (range(1, 3) as $_) {
            $this->post("/api/v1/inventories/{$id}/frames", ['file' => $this->jpeg()], $h)->assertCreated();
        }

        $res = $this->postJson("/api/v1/inventories/{$id}/finish", [], $h)->assertOk()
            ->assertJsonPath('status', 'done')->assertJsonPath('frames', 3)
            ->assertJsonPath('found', 1)->assertJsonPath('unknown', 2)->assertJsonPath('missing', 1);
        $this->assertSame('GX-553-WJ', $res->json('found_list.0.plate'));
        $this->assertSame(2, $res->json('found_list.0.seen'));
        $this->assertSame($clio->id, $res->json('found_list.0.vehicle.id'));
        $this->assertSame($zoe->id, $res->json('missing_list.0.id'));
        $this->assertSame(['FT-208-AZ', 'ZZ-999-ZZ'], array_column($res->json('unknown_list'), 'plate'));

        // Une plaque mal lue s'écarte ; une autre se rattache à la main à une voiture du parc.
        $bad = $res->json('unknown_list.1.id');
        $this->patchJson("/api/v1/inventories/{$id}/plates/{$bad}", ['dismissed' => true], $h)->assertOk()->assertJsonPath('unknown', 1);
        $ft = $res->json('unknown_list.0.id');
        $this->patchJson("/api/v1/inventories/{$id}/plates/{$ft}", ['vehicle_id' => $zoe->id], $h)->assertOk()->assertJsonPath('missing', 0)->assertJsonPath('found', 2);

        $this->post("/api/v1/inventories/{$id}/frames", ['file' => $this->jpeg()], $h)->assertStatus(422);
        $this->getJson('/api/v1/inventories', $h)->assertJsonPath('data.0.id', $id)->assertJsonPath('data.0.user', 'Paul');
    }

    public function test_plaques_lues_par_le_telephone(): void
    {
        $g = Garage::create(['name' => 'Valognes', 'status' => 'pilot']);
        Sanctum::actingAs(User::create(['name' => 'Paul', 'email' => 'p@a.fr', 'password' => 'x', 'role' => 'photographer', 'garage_id' => $g->id]));
        $clio = $g->vehicles()->create(['plate' => 'GX-553-WJ', 'make' => 'Renault', 'model' => 'Clio', 'status' => 'online']);
        $h = ['X-Garage-Id' => $g->id];
        $id = $this->postJson('/api/v1/inventories', [], $h)->json('id');

        $this->postJson("/api/v1/inventories/{$id}/reads", ['plates' => [['plate' => 'GX553WJ', 'seen' => 4], ['plate' => 'FB-301-QA', 'seen' => 1], ['plate' => 'BONJOUR']]], $h)
            ->assertOk()->assertJsonPath('found', 1)->assertJsonPath('unknown', 1);
        $this->postJson("/api/v1/inventories/{$id}/reads", ['plates' => [['plate' => 'GX-553-WJ', 'seen' => 2]]], $h)->assertOk();
        $res = $this->postJson("/api/v1/inventories/{$id}/finish", [], $h)->assertOk();
        $this->assertSame(6, $res->json('found_list.0.seen'));
        $this->assertTrue($res->json('found_list.0.sure'));
        $this->assertSame($clio->id, $res->json('found_list.0.vehicle.id'));
        $this->assertFalse($res->json('unknown_list.0.sure'));
        $this->postJson("/api/v1/inventories/{$id}/reads", ['plates' => [['plate' => 'AA-111-AA']]], $h)->assertStatus(422);
    }

    public function test_position_photo_de_preuve_et_voiture_absente_deux_fois(): void
    {
        // Arrange : un parc de deux voitures, un premier tour où seule la Clio est vue.
        Storage::fake('local');
        $g = Garage::create(['name' => 'Valognes', 'status' => 'pilot']);
        Sanctum::actingAs(User::create(['name' => 'Paul', 'email' => 'p@a.fr', 'password' => 'x', 'role' => 'photographer', 'garage_id' => $g->id]));
        $clio = $g->vehicles()->create(['plate' => 'GX-553-WJ', 'make' => 'Renault', 'model' => 'Clio', 'status' => 'online']);
        $zoe = $g->vehicles()->create(['plate' => 'CL-772-ZE', 'make' => 'Renault', 'model' => 'Zoe', 'status' => 'online']);
        $h = ['X-Garage-Id' => $g->id];
        $first = $this->postJson('/api/v1/inventories', [], $h)->json('id');
        $this->postJson("/api/v1/inventories/{$first}/reads", ['plates' => [['plate' => 'GX-553-WJ', 'seen' => 2]]], $h)->assertOk();
        $this->postJson("/api/v1/inventories/{$first}/finish", [], $h)->assertOk();
        $this->travel(1)->minutes();

        // Act : second tour, Clio vue avec sa position, plaque inconnue photographiée comme preuve.
        $second = $this->postJson('/api/v1/inventories', [], $h)->json('id');
        $this->postJson("/api/v1/inventories/{$second}/reads", ['plates' => [
            ['plate' => 'GX-553-WJ', 'seen' => 2, 'lat' => 49.5101234, 'lng' => -1.4701234],
            ['plate' => 'FB-301-QA', 'seen' => 4],
        ]], $h)->assertOk();
        $this->post("/api/v1/inventories/{$second}/frames", ['file' => $this->jpeg(), 'plate' => 'FB-301-QA'], $h + ['Accept' => 'application/json'])->assertCreated();
        $res = $this->postJson("/api/v1/inventories/{$second}/finish", [], $h)->assertOk();

        // Assert
        $this->assertSame(0, $res->json('pending_frames'), 'la photo de preuve ne passe pas par la lecture IA');
        $this->assertNotNull($res->json('unknown_list.0.image_url'));
        $this->assertSame(4, $res->json('unknown_list.0.seen'));
        $this->assertSame($zoe->id, $res->json('missing_list.0.id'));
        $this->assertTrue($res->json('missing_list.0.missed_before'));
        $this->assertEqualsWithDelta(49.5101234, $res->json('found_list.0.lat'), 0.000001);
        $seen = $this->getJson("/api/v1/vehicles/{$clio->id}", $h)->assertOk()->json('last_seen');
        $this->assertEqualsWithDelta(-1.4701234, $seen['lng'], 0.000001);
        $this->assertNull($this->getJson("/api/v1/vehicles/{$zoe->id}", $h)->json('last_seen'));
    }

    public function test_un_autre_garage_ne_voit_pas_l_inventaire(): void
    {
        $a = Garage::create(['name' => 'A', 'status' => 'pilot']);
        $b = Garage::create(['name' => 'B', 'status' => 'pilot']);
        Sanctum::actingAs(User::create(['name' => 'A', 'email' => 'a@a.fr', 'password' => 'x', 'role' => 'manager', 'garage_id' => $a->id]));
        $id = $this->postJson('/api/v1/inventories', [], ['X-Garage-Id' => $a->id])->json('id');
        Sanctum::actingAs(User::create(['name' => 'B', 'email' => 'b@a.fr', 'password' => 'x', 'role' => 'manager', 'garage_id' => $b->id]));
        $this->getJson("/api/v1/inventories/{$id}", ['X-Garage-Id' => $b->id])->assertNotFound();
    }

    public function test_lieux_d_inventaire_et_derniere_position_d_une_voiture_deplacee(): void
    {
        // Arrange : deux lieux, deux voitures, un gérant qui crée les lieux.
        $g = Garage::create(['name' => 'Valognes', 'status' => 'pilot']);
        $other = Garage::create(['name' => 'Autre', 'status' => 'pilot']);
        Sanctum::actingAs(User::create(['name' => 'Anne', 'email' => 'a@a.fr', 'password' => 'x', 'role' => 'manager', 'garage_id' => $g->id]));
        $clio = $g->vehicles()->create(['plate' => 'GX-553-WJ', 'make' => 'Renault', 'model' => 'Clio', 'status' => 'online']);
        $zoe = $g->vehicles()->create(['plate' => 'CL-772-ZE', 'make' => 'Renault', 'model' => 'Zoe', 'status' => 'online']);
        $megane = $g->vehicles()->create(['plate' => 'EE-222-EE', 'make' => 'Renault', 'model' => 'Megane', 'status' => 'online']);
        $h = ['X-Garage-Id' => $g->id];
        $parc = $this->postJson('/api/v1/inventory-locations', ['name' => ' Parc '], $h)->assertCreated()->assertJsonPath('name', 'Parc')->json('id');
        $atelier = $this->postJson('/api/v1/inventory-locations', ['name' => 'Atelier'], $h)->assertCreated()->json('id');
        $this->postJson('/api/v1/inventory-locations', ['name' => 'Atelier'], $h)->assertStatus(422);
        $this->patchJson("/api/v1/inventory-locations/{$atelier}", ['name' => 'Atelier mécanique'], $h)->assertOk();
        $this->getJson('/api/v1/inventory-locations', $h)->assertJsonCount(2, 'data')->assertJsonPath('data.1.name', 'Atelier mécanique');
        $foreign = \App\Models\InventoryLocation::create(['garage_id' => $other->id, 'name' => 'Ailleurs'])->id;
        $this->postJson('/api/v1/inventories', ['location_id' => $foreign], $h)->assertStatus(422);

        // Act : deux tours en même temps. La Clio est lue au parc à 10 h, puis à l'atelier à 10 h 20 ; la Zoe seulement à l'atelier.
        $this->travelTo('2026-12-09 11:00:00');
        $a = $this->postJson('/api/v1/inventories', ['location_id' => $parc], $h)->assertCreated()->assertJsonPath('location.name', 'Parc')->json('id');
        $b = $this->postJson('/api/v1/inventories', ['location_id' => $atelier], $h)->assertCreated()->json('id');
        // Les lectures de l'atelier arrivent avant celles du parc (téléphone hors réseau) : l'heure de lecture décide, pas l'ordre d'arrivée.
        $this->postJson("/api/v1/inventories/{$b}/reads", ['plates' => [
            ['plate' => 'GX-553-WJ', 'seen' => 2, 'at' => '2026-12-09T10:20:00Z'],
            ['plate' => 'CL-772-ZE', 'seen' => 2, 'at' => '2026-12-09T10:25:00Z'],
        ]], $h)->assertOk();
        $this->postJson("/api/v1/inventories/{$a}/reads", ['plates' => [['plate' => 'GX-553-WJ', 'seen' => 2, 'at' => '2026-12-09T10:00:00Z']]], $h)->assertOk();
        // Une relecture plus ancienne ne recule pas l'heure de la dernière lecture.
        $this->postJson("/api/v1/inventories/{$a}/reads", ['plates' => [['plate' => 'GX-553-WJ', 'seen' => 1, 'at' => '2026-12-09T09:00:00Z']]], $h)->assertOk();

        // Assert : au parc, la Clio est retrouvée puis signalée déplacée, la Zoe est ailleurs, la Megane manque.
        $res = $this->postJson("/api/v1/inventories/{$a}/finish", [], $h)->assertOk()
            ->assertJsonPath('found', 1)->assertJsonPath('elsewhere', 1)->assertJsonPath('missing', 1);
        $this->assertSame('Atelier mécanique', $res->json('found_list.0.moved_to.location'));
        $this->assertStringStartsWith('2026-12-09T10:00:00', $res->json('found_list.0.seen_at'));
        $this->assertSame($zoe->id, $res->json('elsewhere_list.0.id'));
        $this->assertSame('Atelier mécanique', $res->json('elsewhere_list.0.last_seen.location'));
        $this->assertSame($megane->id, $res->json('missing_list.0.id'));
        // À l'atelier, la Clio n'est pas « déplacée » : c'est sa lecture la plus récente.
        $this->getJson("/api/v1/inventories/{$b}", $h)->assertJsonPath('found', 2)->assertJsonPath('found_list.1.moved_to', null)->assertJsonPath('elsewhere', 0)->assertJsonPath('missing', 1);
        $this->getJson("/api/v1/vehicles/{$clio->id}", $h)->assertJsonPath('last_seen.location', 'Atelier mécanique');
        $this->getJson('/api/v1/inventories', $h)->assertJsonPath('data.0.location.name', 'Atelier mécanique');

        // Un lieu supprimé laisse ses inventaires en place.
        $this->deleteJson("/api/v1/inventory-locations/{$atelier}", [], $h)->assertNoContent();
        $this->getJson("/api/v1/inventories/{$b}", $h)->assertOk()->assertJsonPath('location', null);
    }
}
