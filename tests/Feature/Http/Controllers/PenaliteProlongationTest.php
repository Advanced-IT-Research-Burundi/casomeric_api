<?php

namespace Tests\Feature\Http\Controllers;

use App\Models\CategorieMembre;
use App\Models\Configuration;
use App\Models\Credit;
use App\Models\Membre;
use App\Models\Notification;
use App\Models\Prolongation;
use App\Models\User;
use App\Services\PenaliteService;
use Carbon\Carbon;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Mail;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

/**
 * Late penalties and credit extensions.
 * Example credit: 1 200 000 BIF at 0 % over 12 months, approved on 10 January 2026
 * -> 12 installments of 100 000, the first due on 10 February.
 */
final class PenaliteProlongationTest extends TestCase
{
    use RefreshDatabase;

    private User $admin;

    private User $responsable;

    private User $gestionnaire;

    private User $memberUser;

    private Membre $membre;

    protected function setUp(): void
    {
        parent::setUp();
        Mail::fake();

        $this->admin = User::factory()->create(['role' => 'admin']);
        $this->responsable = User::factory()->create(['role' => 'responsable']);
        $this->gestionnaire = User::factory()->create(['role' => 'gestionnaire']);
        $this->memberUser = User::factory()->create(['role' => 'membre']);
        $this->membre = Membre::factory()->create([
            'user_id' => $this->memberUser->id,
            'matricule' => '12345',
            'nom' => 'Ndayishimiye',
            'prenom' => 'Jean',
            'categorie_id' => CategorieMembre::factory()->create()->id,
            'statut' => 'actif',
        ]);

        $this->travelTo(Carbon::create(2026, 1, 10, 9));
    }

    // Penalties ---------------------------------------------------------------

    public function test_months_of_delay_count_every_started_month(): void
    {
        $due = Carbon::create(2026, 2, 10);

        $this->assertSame(0, PenaliteService::moisDeRetard($due, Carbon::create(2026, 2, 10)));
        $this->assertSame(1, PenaliteService::moisDeRetard($due, Carbon::create(2026, 2, 11)));
        $this->assertSame(1, PenaliteService::moisDeRetard($due, Carbon::create(2026, 3, 9)));
        $this->assertSame(2, PenaliteService::moisDeRetard($due, Carbon::create(2026, 3, 11)));
    }

    public function test_no_penalty_while_the_rate_is_zero(): void
    {
        $credit = $this->approvedCredit();

        $this->travelTo(Carbon::create(2026, 3, 15));
        $this->artisan('remboursements:retards')->assertSuccessful();

        $this->assertEquals(0, $credit->remboursements()->sum('penalite'));
        $this->assertEquals(1200000, $credit->fresh()->montant_restant);
    }

    public function test_daily_command_charges_the_penalty_once_per_month_of_delay(): void
    {
        $this->setTaux('taux_penalite_retard', 2);
        $credit = $this->approvedCredit();

        // 15 March: installment 1 (10 Feb) is in its 2nd month of delay, installment 2 (10 Mar) in its 1st.
        $this->travelTo(Carbon::create(2026, 3, 15));
        $this->artisan('remboursements:retards')->assertSuccessful();
        $this->artisan('remboursements:retards')->assertSuccessful(); // twice the same day: no double charge

        $penalites = $credit->remboursements()->orderBy('numero_echeance')->pluck('penalite')->map(fn ($p) => (float) $p)->all();
        $this->assertSame([4000.0, 2000.0, 0.0], array_slice($penalites, 0, 3));

        $credit->refresh();
        $this->assertEquals(1206000, $credit->montant_restant);
        $this->assertEquals(1206000, $credit->montant_total_rembourser);

        // 11 April: one more month for each, and installment 3 (10 Apr) starts.
        $this->travelTo(Carbon::create(2026, 4, 11));
        $this->artisan('remboursements:retards')->assertSuccessful();

        $penalites = $credit->remboursements()->orderBy('numero_echeance')->pluck('penalite')->map(fn ($p) => (float) $p)->all();
        $this->assertSame([6000.0, 4000.0, 2000.0], array_slice($penalites, 0, 3));
        $this->assertEquals(1212000, $credit->fresh()->montant_restant);
    }

    public function test_paying_a_late_installment_includes_its_penalty(): void
    {
        $this->setTaux('taux_penalite_retard', 2);
        $credit = $this->approvedCredit();
        $this->travelTo(Carbon::create(2026, 2, 20));
        $this->artisan('remboursements:retards')->assertSuccessful();

        $first = $credit->remboursements()->orderBy('numero_echeance')->first();
        $this->assertEquals(102000, $first->reste_du);

        Sanctum::actingAs($this->admin);
        $this->payInstallment($first->id)->assertOk();

        $first->refresh();
        $this->assertSame('paye', $first->statut);
        $this->assertEquals(102000, $first->montant_paye);
        $this->assertEquals(1100000, $credit->fresh()->montant_restant);
    }

    public function test_paying_only_the_planned_amount_leaves_the_penalty_due(): void
    {
        $this->setTaux('taux_penalite_retard', 2);
        $credit = $this->approvedCredit();
        $this->travelTo(Carbon::create(2026, 2, 20));
        $this->artisan('remboursements:retards')->assertSuccessful();
        $first = $credit->remboursements()->orderBy('numero_echeance')->first();

        Sanctum::actingAs($this->admin);
        $this->payInstallment($first->id, 100000)->assertOk();

        $first->refresh();
        $this->assertSame('en_retard', $first->statut);
        $this->assertEquals(2000, $first->reste_du);

        // No new penalty on a penalty: only the unpaid installment itself is charged.
        $this->travelTo(Carbon::create(2026, 3, 11));
        $this->artisan('remboursements:retards')->assertSuccessful();
        $this->assertEquals(2000, $first->fresh()->penalite);
    }

    public function test_staff_can_waive_a_penalty_and_the_credit_follows(): void
    {
        $this->setTaux('taux_penalite_retard', 2);
        $credit = $this->approvedCredit();
        $this->travelTo(Carbon::create(2026, 2, 20));
        $this->artisan('remboursements:retards')->assertSuccessful();
        $first = $credit->remboursements()->orderBy('numero_echeance')->first();

        Sanctum::actingAs($this->memberUser);
        $this->postJson("/api/remboursements/{$first->id}/penalite", ['penalite' => 0])->assertForbidden();

        Sanctum::actingAs($this->gestionnaire);
        $this->postJson("/api/remboursements/{$first->id}/penalite", ['penalite' => 0])->assertOk();

        $this->assertEquals(0, $first->fresh()->penalite);
        $this->assertEquals(1200000, $credit->fresh()->montant_restant);
        $this->assertEquals(1200000, $credit->fresh()->montant_total_rembourser);
    }

    // Extension ---------------------------------------------------------------

    public function test_member_asks_and_responsable_approves_an_extension(): void
    {
        $credit = $this->approvedCredit();
        $this->payTwoInstallments($credit); // 1 000 000 left, 10 installments open

        Sanctum::actingAs($this->memberUser);
        $response = $this->postJson("/api/credits/{$credit->id}/prolongations", [
            'mois_supplementaires' => 6,
            'motif' => 'Frais médicaux',
        ])->assertCreated();
        $prolongation = Prolongation::findOrFail($response->json('data.id'));
        $this->assertSame('en_attente', $prolongation->statut);
        $this->assertEquals(30000, $prolongation->supplement, 'expected cost shown with the request');
        $this->assertTrue(Notification::where('assignee_id', $this->responsable->id)->exists());

        // Nothing changes until it is approved.
        $this->assertEquals(1000000, $credit->fresh()->montant_restant);

        Sanctum::actingAs($this->gestionnaire);
        $this->postJson("/api/prolongations/{$prolongation->id}/approuver")->assertForbidden();

        Sanctum::actingAs($this->responsable);
        $this->postJson("/api/prolongations/{$prolongation->id}/approuver")->assertOk();

        $credit->refresh();
        // 3 % of 1 000 000 for one year (6 months) of extension.
        $this->assertEquals(1030000, $credit->montant_restant);
        $this->assertEquals(1230000, $credit->montant_total_rembourser);
        $this->assertSame(18, (int) $credit->duree_mois);

        $ouvertes = $credit->remboursements()->where('statut', '!=', 'paye')->orderBy('numero_echeance')->get();
        $this->assertCount(16, $ouvertes, '10 open installments + 6 months');
        $this->assertEquals(1030000, round($ouvertes->sum('reste_du'), 2), 'the new schedule adds up to what is owed');
        $this->assertEquals(64375, $credit->montant_mensualite);
        $this->assertSame(3, $ouvertes->first()->numero_echeance);
        $this->assertSame('2026-04-10', $ouvertes->first()->date_echeance->toDateString(), 'first new installment keeps the next due date');
        $this->assertSame(2, $credit->remboursements()->where('statut', 'paye')->count(), 'paid installments are kept');

        $prolongation->refresh();
        $this->assertSame('approuve', $prolongation->statut);
        $this->assertEquals(1000000, $prolongation->montant_restant_avant);
        $this->assertEquals(1030000, $prolongation->montant_restant_apres);
        $this->assertTrue(Notification::where('assignee_id', $this->memberUser->id)->where('title', 'Prolongation de crédit approuvée')->exists());
    }

    public function test_each_started_year_of_extension_adds_the_rate(): void
    {
        $credit = $this->approvedCredit();

        Sanctum::actingAs($this->admin);
        $id = $this->postJson("/api/credits/{$credit->id}/prolongations", ['mois_supplementaires' => 13])
            ->assertCreated()->json('data.id');
        $this->postJson("/api/prolongations/{$id}/approuver")->assertOk();

        // 13 months = 2 years started -> 6 % of 1 200 000.
        $this->assertEquals(1272000, $credit->fresh()->montant_restant);
        $this->assertCount(25, $credit->remboursements()->where('statut', '!=', 'paye')->get());
    }

    public function test_extension_keeps_partial_payments_and_penalties(): void
    {
        $this->setTaux('taux_penalite_retard', 2);
        $credit = $this->approvedCredit();

        // 20 Feb: installment 1 is late (penalty 2 000), 30 000 paid on it.
        $this->travelTo(Carbon::create(2026, 2, 20));
        $this->artisan('remboursements:retards')->assertSuccessful();
        $first = $credit->remboursements()->orderBy('numero_echeance')->first();
        Sanctum::actingAs($this->admin);
        $this->payInstallment($first->id, 30000)->assertOk();
        $this->assertEquals(1172000, $credit->fresh()->montant_restant);

        $id = $this->postJson("/api/credits/{$credit->id}/prolongations", ['mois_supplementaires' => 3])
            ->assertCreated()->json('data.id');
        $this->postJson("/api/prolongations/{$id}/approuver")->assertOk();

        $credit->refresh();
        $supplement = round(1172000 * 0.03);
        $this->assertEquals(1172000 + $supplement, $credit->montant_restant);

        $first->refresh();
        $this->assertSame('paye', $first->statut, 'partly paid installment closed at what was paid');
        $this->assertEquals(30000, $first->montant_prevu);

        $ouvertes = $credit->remboursements()->where('statut', '!=', 'paye')->orderBy('numero_echeance')->get();
        $this->assertCount(14, $ouvertes, '11 unpaid installments + 3 months');
        $this->assertEquals($credit->montant_restant, round($ouvertes->sum('reste_du'), 2));
        $this->assertEquals(2000, $credit->remboursements()->sum('penalite'), 'penalty still owed, carried on the new schedule');
        // 10 March was still ahead on 20 Feb: the new schedule starts there.
        $this->assertSame('2026-03-10', $ouvertes->first()->date_echeance->toDateString());
    }

    public function test_extension_requests_are_checked(): void
    {
        $credit = $this->approvedCredit();

        // Someone else's credit.
        $other = User::factory()->create(['role' => 'membre']);
        Sanctum::actingAs($other);
        $this->postJson("/api/credits/{$credit->id}/prolongations", ['mois_supplementaires' => 6])->assertForbidden();

        Sanctum::actingAs($this->memberUser);
        $this->postJson("/api/credits/{$credit->id}/prolongations", ['mois_supplementaires' => 0])->assertStatus(422);
        $this->postJson("/api/credits/{$credit->id}/prolongations", ['mois_supplementaires' => 6])->assertCreated();
        $this->postJson("/api/credits/{$credit->id}/prolongations", ['mois_supplementaires' => 3])
            ->assertStatus(422); // one pending request at a time

        // A credit not granted yet cannot be extended.
        $pending = Credit::create($this->creditData());
        $this->postJson("/api/credits/{$pending->id}/prolongations", ['mois_supplementaires' => 6])->assertStatus(422);
    }

    public function test_rejected_extension_changes_nothing(): void
    {
        $credit = $this->approvedCredit();

        Sanctum::actingAs($this->memberUser);
        $id = $this->postJson("/api/credits/{$credit->id}/prolongations", ['mois_supplementaires' => 6])->json('data.id');

        Sanctum::actingAs($this->responsable);
        $this->postJson("/api/prolongations/{$id}/rejeter", ['commentaire' => 'Dossier incomplet'])->assertOk();
        $this->postJson("/api/prolongations/{$id}/approuver")->assertStatus(422); // already decided

        $credit->refresh();
        $this->assertEquals(1200000, $credit->montant_restant);
        $this->assertCount(12, $credit->remboursements);
        $this->assertSame('rejete', Prolongation::find($id)->statut);
        $this->assertTrue(Notification::where('assignee_id', $this->memberUser->id)->where('title', 'Prolongation de crédit refusée')->exists());

        // The member sees the decision on the credit.
        Sanctum::actingAs($this->memberUser);
        $this->getJson("/api/credits/{$credit->id}")->assertOk()->assertJsonPath('data.prolongations.0.statut', 'rejete');
    }

    public function test_extension_rate_comes_from_the_configuration(): void
    {
        $this->setTaux('taux_prolongation_credit', 5);
        $credit = $this->approvedCredit();

        Sanctum::actingAs($this->admin);
        $id = $this->postJson("/api/credits/{$credit->id}/prolongations", ['mois_supplementaires' => 12])->json('data.id');
        $this->postJson("/api/prolongations/{$id}/approuver")->assertOk();

        $this->assertEquals(1260000, $credit->fresh()->montant_restant);
    }

    // Helpers -----------------------------------------------------------------

    private function setTaux(string $cle, float $valeur): void
    {
        Configuration::updateOrCreate(['cle' => $cle], ['valeur' => (string) $valeur]);
    }

    private function creditData(): array
    {
        return [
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
        ];
    }

    private function approvedCredit(): Credit
    {
        $credit = Credit::create($this->creditData());

        Sanctum::actingAs($this->admin);
        $this->postJson("/api/credits/approuve/{$credit->id}")->assertOk();

        return $credit->fresh();
    }

    private function payTwoInstallments(Credit $credit): void
    {
        Sanctum::actingAs($this->admin);
        foreach ($credit->remboursements()->orderBy('numero_echeance')->take(2)->get() as $echeance) {
            $this->payInstallment($echeance->id)->assertOk();
        }
    }

    private function payInstallment(int $id, ?float $amount = null)
    {
        return $this->post("/api/remboursements/{$id}/approve", array_filter([
            'montant_paye' => $amount,
            'preuve_paiement' => UploadedFile::fake()->create('preuve.pdf', 10, 'application/pdf'),
        ]), ['Accept' => 'application/json']);
    }
}
