<?php

namespace Tests\Feature\Http\Controllers;

use App\Models\CategorieMembre;
use App\Models\Cotisation;
use App\Models\Credit;
use App\Models\Membre;
use App\Models\User;
use App\Services\ImportationService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Mail;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

/**
 * Imported rows (monthly salary-deduction file) and rows entered in the app
 * are shown together in the same lists, with their source.
 */
final class ListesMelangeesTest extends TestCase
{
    use RefreshDatabase;

    private User $admin;

    private Membre $membre;

    protected function setUp(): void
    {
        parent::setUp();
        Mail::fake();

        $this->admin = User::factory()->create(['role' => 'admin']);
        $this->membre = Membre::factory()->create([
            'user_id' => User::factory()->create(['role' => 'membre'])->id,
            'matricule' => '12345',
            'nom' => 'Ndayishimiye',
            'prenom' => 'Jean',
            'categorie_id' => CategorieMembre::factory()->create()->id,
            'statut' => 'actif',
        ]);
    }

    public function test_cotisations_list_mixes_imported_and_entered_rows_by_payment_date(): void
    {
        Cotisation::create([
            'membre_id' => $this->membre->id,
            'matricule' => '12345',
            'montant' => 4000,
            'devise' => 'FBU',
            'date_paiement' => '2026-09-15',
            'statut' => 'paye',
            'mode_paiement' => '1',
            'reference_paiement' => 'REF-SEPT',
        ]);
        // File of October: one known member, one without a member record yet.
        app(ImportationService::class)->processImport([
            ['matricule' => '12345', 'name' => 'Jean Ndayishimiye', 'retenu' => 4000],
            ['matricule' => '99999', 'name' => 'Alice Irakoze', 'retenu' => 2000],
        ], '2026-10');

        Sanctum::actingAs($this->admin);
        $rows = $this->getJson('/api/cotisations')->assertOk()->json('data.data');

        $this->assertCount(3, $rows);
        $this->assertSame(['importation', 'importation', 'application'], array_column($rows, 'source'), 'latest payment first');
        $this->assertContains('Irakoze Alice', array_column($rows, 'membre_nom'), 'name from the file when there is no member');

        // Search finds an imported row by the file's matricule.
        $this->assertCount(1, $this->getJson('/api/cotisations?search=99999')->json('data.data'));

        // Filter by source.
        $this->assertCount(1, $this->getJson('/api/cotisations?source=application')->json('data.data'));
        $this->assertCount(2, $this->getJson('/api/cotisations?source=importation')->json('data.data'));
    }

    public function test_member_created_after_the_import_gets_its_cotisations(): void
    {
        app(ImportationService::class)->processImport([
            ['matricule' => '99999', 'name' => 'Alice Irakoze', 'retenu' => 2000],
        ], '2026-10');
        $cotisation = Cotisation::where('matricule', '99999')->firstOrFail();
        $this->assertNull($cotisation->membre_id);

        $membre = Membre::factory()->create([
            'user_id' => User::factory()->create(['role' => 'membre'])->id,
            'matricule' => '99999',
            'categorie_id' => $this->membre->categorie_id,
        ]);

        $this->assertSame($membre->id, $cotisation->fresh()->membre_id);
    }

    public function test_repayments_paid_by_the_import_are_marked_and_listed_with_the_others(): void
    {
        $credit = Credit::create([
            'membre_id' => $this->membre->id,
            'montant_demande' => 1200000,
            'montant_accorde' => 0,
            'taux_interet' => 0,
            'duree_mois' => 12,
            'montant_total_rembourser' => 1200000,
            'montant_mensualite' => 100000,
            'date_demande' => now(),
            'statut' => 'en_attente',
            'created_by' => $this->admin->id,
            'user_id' => $this->admin->id,
        ]);
        Sanctum::actingAs($this->admin);
        $this->postJson("/api/credits/approuve/{$credit->id}")->assertOk();

        app(ImportationService::class)->processImport([[
            'matricule' => '12345', 'name' => 'Jean Ndayishimiye',
            'global' => 1200000, 'regle' => 100000, 'restant' => 1100000, 'retenu' => 100000,
        ]], now()->format('Y-m'));

        $first = $credit->remboursements()->orderBy('numero_echeance')->first();
        $this->assertTrue($first->is_import);
        $this->assertSame('importation', $first->source);

        $rows = $this->getJson('/api/remboursements?per_page=50')->assertOk()->json('data.data');
        $this->assertCount(12, $rows);
        $this->assertSame('importation', $rows[array_search($first->id, array_column($rows, 'id'))]['source']);

        $this->assertCount(1, $this->getJson('/api/remboursements?source=importation')->json('data.data'));
        $this->assertCount(11, $this->getJson('/api/remboursements?per_page=50&filter[source]=application')->json('data.data'));
        $this->assertCount(12, $this->getJson('/api/remboursements?per_page=50&search=12345')->json('data.data'));
        $this->getJson('/api/remboursements?filter[inexistant]=x')->assertOk(); // unknown column ignored, no SQL error
    }
}
