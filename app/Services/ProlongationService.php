<?php

namespace App\Services;

use App\Models\Configuration;
use App\Models\Credit;
use App\Models\Notification;
use App\Models\Prolongation;
use App\Models\Remboursement;
use App\Models\User;
use Carbon\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * Extending a credit's repayment period.
 *
 * The member (or staff for them) asks for N more months; an admin or a responsable
 * approves or rejects. On approval:
 *
 *   supplément = reste dû × taux % × années de prolongation commencées
 *                (configuration "taux_prolongation_credit", 3 % by default;
 *                 1 to 12 months = 1 year, 13 to 24 months = 2 years...)
 *   nouveau reste dû = reste dû + supplément
 *
 * and the unpaid part of the schedule is rebuilt over (unpaid installments + N) months:
 *   - an installment partly paid is closed at what was paid, its remainder moves to the new schedule;
 *   - unpaid installments are replaced by new ones of equal amount (the last absorbs rounding);
 *   - late penalties already charged stay owed: they are carried on the first new installment;
 *   - the first new installment keeps the date of the first unpaid one, or falls one month
 *     from today if that date is already past.
 */
class ProlongationService
{
    public const CLE_TAUX = 'taux_prolongation_credit';

    public const MOIS_MAX = 60;

    public function taux(): float
    {
        return max(0, Configuration::nombre(self::CLE_TAUX, 3));
    }

    /** Extra cost of an extension: taux % of what is owed, per year of extension started. */
    public function supplement(float $resteDu, int $mois): float
    {
        $annees = (int) ceil(max(1, $mois) / 12);

        return round($resteDu * $this->taux() / 100 * $annees);
    }

    public function demander(Credit $credit, int $mois, ?string $motif, User $auteur): Prolongation
    {
        return DB::transaction(function () use ($credit, $mois, $motif, $auteur) {
            $credit = Credit::whereKey($credit->id)->lockForUpdate()->firstOrFail();

            if (! $credit->isInRepayment() || (float) $credit->montant_restant <= 0) {
                throw ValidationException::withMessages([
                    'credit' => "Seul un crédit en cours de remboursement peut être prolongé (statut : {$credit->statut}).",
                ]);
            }
            if ($credit->prolongations()->where('statut', 'en_attente')->exists()) {
                throw ValidationException::withMessages([
                    'credit' => 'Une demande de prolongation est déjà en attente pour ce crédit.',
                ]);
            }

            $prolongation = $credit->prolongations()->create([
                'mois_supplementaires' => $mois,
                'motif' => $motif,
                'statut' => 'en_attente',
                'taux' => $this->taux(),
                'montant_restant_avant' => $credit->montant_restant,
                'supplement' => $this->supplement((float) $credit->montant_restant, $mois),
                'demande_par' => $auteur->id,
            ]);

            $membre = $credit->membre;
            $nomMembre = trim(($membre?->nom ?? '').' '.($membre?->prenom ?? ''));
            foreach (User::whereIn('role', ['admin', 'responsable'])->where('id', '!=', $auteur->id)->get() as $decideur) {
                Notification::addNotification(
                    "Demande de prolongation de {$mois} mois pour le crédit n° {$credit->id} de {$nomMembre}"
                        .' (reste dû : '.$this->bif((float) $credit->montant_restant).').',
                    $decideur->id,
                    'Demande de prolongation de crédit',
                    'credit'
                );
            }

            return $prolongation;
        });
    }

    public function approuver(Prolongation $prolongation, User $decideur, ?string $commentaire = null): Prolongation
    {
        return DB::transaction(function () use ($prolongation, $decideur, $commentaire) {
            $prolongation = Prolongation::whereKey($prolongation->id)->lockForUpdate()->firstOrFail();
            $credit = Credit::whereKey($prolongation->credit_id)->lockForUpdate()->firstOrFail();
            $this->verifierEnAttente($prolongation);

            if (! $credit->isInRepayment() || (float) $credit->montant_restant <= 0) {
                throw ValidationException::withMessages([
                    'credit' => "Ce crédit n'est plus en remboursement (statut : {$credit->statut}).",
                ]);
            }

            $mois = (int) $prolongation->mois_supplementaires;
            $resteAvant = round((float) $credit->montant_restant, 2);
            $supplement = $this->supplement($resteAvant, $mois);
            $resteApres = round($resteAvant + $supplement, 2);

            [$nombre, $mensualite, $dateFin] = $this->reechelonner($credit, $resteApres, $mois);

            $credit->montant_restant = $resteApres;
            $credit->montant_total_rembourser = round((float) $credit->montant_total_rembourser + $supplement, 2);
            $credit->duree_mois = (int) $credit->duree_mois + $mois;
            $credit->montant_mensualite = $mensualite;
            $credit->date_fin = $dateFin;
            $credit->save();

            $prolongation->fill([
                'statut' => 'approuve',
                'taux' => $this->taux(),
                'montant_restant_avant' => $resteAvant,
                'supplement' => $supplement,
                'montant_restant_apres' => $resteApres,
                'nombre_echeances' => $nombre,
                'nouvelle_mensualite' => $mensualite,
                'commentaire' => $commentaire,
                'traite_par' => $decideur->id,
                'date_traitement' => now(),
            ])->save();

            $this->notifierMembre(
                $credit,
                'Prolongation de crédit approuvée',
                "Votre demande de prolongation de {$mois} mois du crédit n° {$credit->id} a été approuvée. "
                    .'Supplément : '.$this->bif($supplement).'. Nouveau reste dû : '.$this->bif($resteApres)
                    ." en {$nombre} mensualités de ".$this->bif($mensualite).'.'
            );

            return $prolongation;
        });
    }

    public function rejeter(Prolongation $prolongation, User $decideur, ?string $commentaire = null): Prolongation
    {
        return DB::transaction(function () use ($prolongation, $decideur, $commentaire) {
            $prolongation = Prolongation::whereKey($prolongation->id)->lockForUpdate()->firstOrFail();
            $this->verifierEnAttente($prolongation);

            $prolongation->fill([
                'statut' => 'rejete',
                'commentaire' => $commentaire,
                'traite_par' => $decideur->id,
                'date_traitement' => now(),
            ])->save();

            $credit = $prolongation->credit;
            $this->notifierMembre(
                $credit,
                'Prolongation de crédit refusée',
                "Votre demande de prolongation du crédit n° {$credit->id} a été refusée."
                    .($commentaire ? " Motif : {$commentaire}" : '')
            );

            return $prolongation;
        });
    }

    /**
     * Rebuild the unpaid part of the schedule so that it adds up to $resteDu.
     *
     * @return array{0: int, 1: float, 2: Carbon} number of new installments, monthly amount, last due date
     */
    private function reechelonner(Credit $credit, float $resteDu, int $moisSupplementaires): array
    {
        $ouvertes = $credit->remboursements()
            ->where('statut', '!=', 'paye')
            ->orderBy('numero_echeance')
            ->lockForUpdate()
            ->get();

        // The new schedule starts at the first installment nothing was paid on (a partly paid one is closed).
        $premiereNonPayee = $ouvertes->first(fn ($e) => (float) $e->montant_paye <= 0);
        $premiereDate = $premiereNonPayee?->date_echeance ? Carbon::parse($premiereNonPayee->date_echeance) : null;
        $penalites = 0.0;

        foreach ($ouvertes as $echeance) {
            $paye = (float) $echeance->montant_paye;
            $penalite = (float) $echeance->penalite;

            if ($paye > 0) {
                // Closed at what was paid; payments cover the installment before its penalty.
                $penaliteCouverte = max(0, min($penalite, $paye - (float) $echeance->montant_prevu));
                $penalites += $penalite - $penaliteCouverte;
                $echeance->montant_prevu = round($paye - $penaliteCouverte, 2);
                $echeance->penalite = $penaliteCouverte;
                $echeance->statut = 'paye';
                $echeance->save();
            } else {
                $penalites += $penalite;
                $echeance->delete();
            }
        }

        $nombre = $ouvertes->where('montant_paye', '<=', 0)->count() + $moisSupplementaires;
        $nombre = max(1, $nombre);

        $debut = ($premiereDate && $premiereDate->isAfter(today()))
            ? $premiereDate
            : today()->addMonthNoOverflow();

        $penalites = round(min($penalites, $resteDu), 2);
        $principal = round($resteDu - $penalites, 2);
        $mensualite = round($principal / $nombre);
        $derniere = round($principal - $mensualite * ($nombre - 1), 2);
        $numero = (int) $credit->remboursements()->max('numero_echeance');

        $date = $debut->copy();
        for ($i = 1; $i <= $nombre; $i++) {
            $date = $debut->copy()->addMonthsNoOverflow($i - 1);
            Remboursement::create([
                'credit_id' => $credit->id,
                'numero_echeance' => $numero + $i,
                'montant_prevu' => $i === $nombre ? $derniere : $mensualite,
                'montant_paye' => 0,
                'date_echeance' => $date->toDateString(),
                'date_paiement' => null,
                'statut' => 'prevu',
                'penalite' => $i === 1 ? $penalites : 0,
            ]);
        }

        return [$nombre, (float) $mensualite, $date];
    }

    private function verifierEnAttente(Prolongation $prolongation): void
    {
        if (! $prolongation->isPending()) {
            throw ValidationException::withMessages([
                'prolongation' => "Cette demande de prolongation a déjà été traitée (statut : {$prolongation->statut}).",
            ]);
        }
    }

    private function notifierMembre(Credit $credit, string $titre, string $message): void
    {
        if ($userId = $credit->membre?->user_id) {
            Notification::addNotification($message, $userId, $titre, 'credit');
        }
    }

    private function bif(float $montant): string
    {
        return number_format($montant, 0, ',', ' ').' BIF';
    }
}
