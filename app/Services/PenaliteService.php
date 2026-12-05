<?php

namespace App\Services;

use App\Models\Configuration;
use App\Models\Credit;
use App\Models\Remboursement;
use Carbon\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * Late penalties on credit installments.
 *
 * Rule (configuration "taux_penalite_retard", % per month, 0 = no penalty):
 *   for each month of delay started on an unpaid installment, the penalty grows by
 *   taux % of what is still unpaid on the installment itself (penalties are not
 *   charged on penalties).
 *
 *   Example, taux 2 %, installment of 100 000 due on 10 March, nothing paid:
 *     11 March -> 1st month of delay -> penalty 2 000
 *     11 April -> 2nd month          -> penalty 4 000
 *
 * The penalty is part of what is due: it is added to the installment's "penalite",
 * to the credit's amount still owed and to its total to repay, so payments
 * (RemboursementService) settle it like the rest.
 * "mois_penalises" remembers how many months were already charged, so running
 * the command several times a day or a month never charges twice.
 */
class PenaliteService
{
    public const CLE_TAUX = 'taux_penalite_retard';

    public function taux(): float
    {
        return max(0, Configuration::nombre(self::CLE_TAUX, 0));
    }

    /**
     * Months of delay started on $aujourdHui for an installment due on $echeance
     * (0 while it is not past due).
     */
    public static function moisDeRetard(Carbon $echeance, Carbon $aujourdHui): int
    {
        $echeance = $echeance->copy()->startOfDay();
        $aujourdHui = $aujourdHui->copy()->startOfDay();

        if ($aujourdHui->lte($echeance)) {
            return 0;
        }

        // Whole months already elapsed, +1 for the month that has started.
        return (int) floor($echeance->diffInMonths($aujourdHui, true)) + 1;
    }

    /**
     * Charge the penalties due on $aujourdHui on every late installment.
     * Returns the number of installments whose penalty went up.
     */
    public function appliquer(?Carbon $aujourdHui = null): int
    {
        $taux = $this->taux();
        if ($taux <= 0) {
            return 0;
        }
        $aujourdHui ??= today();

        $echeances = Remboursement::query()
            ->where('statut', 'en_retard')
            ->whereDate('date_echeance', '<', $aujourdHui->toDateString())
            ->whereHas('credit', fn ($q) => $q->where('montant_restant', '>', 0))
            ->orderBy('credit_id')
            ->get();

        $nombre = 0;
        foreach ($echeances as $echeance) {
            if ($this->penaliser($echeance, $taux, $aujourdHui)) {
                $nombre++;
            }
        }

        return $nombre;
    }

    private function penaliser(Remboursement $echeance, float $taux, Carbon $aujourdHui): bool
    {
        return DB::transaction(function () use ($echeance, $taux, $aujourdHui) {
            $echeance = Remboursement::whereKey($echeance->id)->lockForUpdate()->first();
            $credit = Credit::whereKey($echeance?->credit_id)->lockForUpdate()->first();
            if (! $echeance || ! $credit || $echeance->statut === 'paye' || ! $credit->isInRepayment()) {
                return false;
            }

            $mois = self::moisDeRetard(Carbon::parse($echeance->date_echeance), $aujourdHui);
            $nouveauxMois = $mois - (int) $echeance->mois_penalises;
            if ($nouveauxMois <= 0) {
                return false;
            }

            // Base: what is still unpaid on the installment itself, without its penalty.
            $base = max(0, (float) $echeance->montant_prevu - (float) $echeance->montant_paye);
            $ajout = round($base * $taux / 100 * $nouveauxMois);

            $echeance->mois_penalises = $mois;
            $echeance->penalite = (float) $echeance->penalite + $ajout;
            $echeance->save();

            if ($ajout <= 0) {
                return false;
            }

            $credit->montant_restant = round((float) $credit->montant_restant + $ajout, 2);
            $credit->montant_total_rembourser = round((float) $credit->montant_total_rembourser + $ajout, 2);
            $credit->save();

            return true;
        });
    }

    /**
     * Staff changes the penalty of one installment by hand (for example to waive it):
     * the credit's amount owed and total follow the difference.
     */
    public function modifier(Remboursement $echeance, float $penalite): Remboursement
    {
        return DB::transaction(function () use ($echeance, $penalite) {
            $echeance = Remboursement::whereKey($echeance->id)->lockForUpdate()->firstOrFail();
            $credit = Credit::whereKey($echeance->credit_id)->lockForUpdate()->firstOrFail();

            $penalite = max(0, round($penalite, 2));
            // What was already paid on the penalty cannot be taken back.
            $dejaPayeSurPenalite = max(0, (float) $echeance->montant_paye - (float) $echeance->montant_prevu);
            if ($penalite < $dejaPayeSurPenalite - 0.009) {
                throw ValidationException::withMessages([
                    'penalite' => 'La pénalité ne peut pas être inférieure à ce qui a déjà été payé dessus ('
                        .number_format($dejaPayeSurPenalite, 0, ',', ' ').' BIF).',
                ]);
            }

            $ecart = $penalite - (float) $echeance->penalite;
            if (abs($ecart) < 0.005) {
                return $echeance;
            }

            $echeance->penalite = $penalite;
            // Waiving the penalty may leave nothing to pay on an installment already paid otherwise.
            if ($echeance->statut !== 'paye' && (float) $echeance->montant_paye > 0 && $echeance->reste_du <= 0.009) {
                $echeance->statut = 'paye';
            }
            $echeance->save();

            $credit->montant_restant = max(0, round((float) $credit->montant_restant + $ecart, 2));
            $credit->montant_total_rembourser = round((float) $credit->montant_total_rembourser + $ecart, 2);
            if ($credit->montant_restant <= 0 && $credit->isInRepayment()) {
                $credit->statut = 'termine';
            }
            $credit->save();

            return $echeance;
        });
    }
}
