<?php

namespace App\Console\Commands;

use App\Models\Remboursement;
use App\Services\PenaliteService;
use Illuminate\Console\Command;

/**
 * Marks as "en_retard" every planned installment whose due date has passed
 * on a credit that is being repaid. Runs every day (routes/console.php).
 *
 * Then charges the late penalties (PenaliteService, configuration "taux_penalite_retard").
 */
class MarquerEcheancesEnRetard extends Command
{
    protected $signature = 'remboursements:retards';

    protected $description = 'Marque en retard les échéances non payées dont la date est dépassée et applique les pénalités';

    public function handle(PenaliteService $penalites): int
    {
        $nombre = Remboursement::query()
            ->where('statut', 'prevu')
            ->whereDate('date_echeance', '<', today())
            ->whereHas('credit', function ($q) {
                $q->where('montant_restant', '>', 0)
                    ->where(function ($q) {
                        $q->where('statut', 'approuve')
                            ->orWhere(function ($q) {
                                $q->where('statut', 'en_cours')->whereNotNull('date_approbation');
                            });
                    });
            })
            ->update(['statut' => 'en_retard']);

        $this->info("{$nombre} échéance(s) marquée(s) en retard.");

        $penalisees = $penalites->appliquer();
        $this->info($penalites->taux() > 0
            ? "{$penalisees} échéance(s) pénalisée(s) ({$penalites->taux()} % par mois de retard)."
            : 'Pénalités désactivées (taux_penalite_retard = 0).');

        return self::SUCCESS;
    }
}
