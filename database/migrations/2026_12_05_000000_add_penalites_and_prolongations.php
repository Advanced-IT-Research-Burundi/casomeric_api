<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Pénalités de retard et prolongation des crédits.
 *
 *  - remboursements.mois_penalises : nombre de mois de retard déjà pénalisés sur l'échéance,
 *    pour que la commande quotidienne n'ajoute la pénalité qu'une fois par mois de retard.
 *  - prolongations : demandes de prolongation d'un crédit (membre ou personnel) et leur décision.
 *  - deux paramètres dans `configurations` :
 *      taux_penalite_retard     (% par mois de retard, 0 = pas de pénalité)
 *      taux_prolongation_credit (% du reste dû ajouté par année de prolongation)
 */
return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasColumn('remboursements', 'mois_penalises')) {
            Schema::table('remboursements', function (Blueprint $table) {
                $table->unsignedInteger('mois_penalises')->default(0)->after('penalite');
            });
        }

        if (! Schema::hasTable('prolongations')) {
            Schema::create('prolongations', function (Blueprint $table) {
                $table->id();
                $table->foreignId('credit_id')->constrained('credits')->cascadeOnDelete();
                $table->unsignedInteger('mois_supplementaires');
                $table->text('motif')->nullable();
                $table->string('statut')->default('en_attente'); // en_attente, approuve, rejete
                $table->decimal('taux', 5, 2)->nullable();
                $table->decimal('montant_restant_avant', 12, 2)->nullable();
                $table->decimal('supplement', 12, 2)->nullable();
                $table->decimal('montant_restant_apres', 12, 2)->nullable();
                $table->unsignedInteger('nombre_echeances')->nullable();
                $table->decimal('nouvelle_mensualite', 12, 2)->nullable();
                $table->text('commentaire')->nullable();
                $table->foreignId('demande_par')->nullable()->constrained('users')->nullOnDelete();
                $table->foreignId('traite_par')->nullable()->constrained('users')->nullOnDelete();
                $table->timestamp('date_traitement')->nullable();
                $table->timestamps();
            });
        }

        $parametres = [
            [
                'cle' => 'taux_penalite_retard',
                'valeur' => '0',
                'description' => 'Pénalité de retard : pourcentage de ce qui reste dû sur une échéance, ajouté pour chaque mois de retard commencé. 0 = pas de pénalité.',
            ],
            [
                'cle' => 'taux_prolongation_credit',
                'valeur' => '3',
                'description' => "Prolongation d'un crédit : pourcentage du reste dû ajouté pour chaque année de prolongation commencée.",
            ],
        ];

        foreach ($parametres as $parametre) {
            if (! DB::table('configurations')->where('cle', $parametre['cle'])->exists()) {
                DB::table('configurations')->insert($parametre + ['created_at' => now(), 'updated_at' => now()]);
            }
        }
    }

    public function down(): void
    {
        Schema::dropIfExists('prolongations');

        if (Schema::hasColumn('remboursements', 'mois_penalises')) {
            Schema::table('remboursements', function (Blueprint $table) {
                $table->dropColumn('mois_penalises');
            });
        }

        DB::table('configurations')->whereIn('cle', ['taux_penalite_retard', 'taux_prolongation_credit'])->delete();
    }
};
