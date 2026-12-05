<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * Request to extend a credit's repayment period (ProlongationService).
 * statut: en_attente -> approuve | rejete.
 */
class Prolongation extends Model
{
    protected $fillable = [
        'credit_id',
        'mois_supplementaires',
        'motif',
        'statut',
        'taux',
        'montant_restant_avant',
        'supplement',
        'montant_restant_apres',
        'nombre_echeances',
        'nouvelle_mensualite',
        'commentaire',
        'demande_par',
        'traite_par',
        'date_traitement',
    ];

    protected function casts(): array
    {
        return [
            'credit_id' => 'integer',
            'mois_supplementaires' => 'integer',
            'taux' => 'decimal:2',
            'montant_restant_avant' => 'decimal:2',
            'supplement' => 'decimal:2',
            'montant_restant_apres' => 'decimal:2',
            'nombre_echeances' => 'integer',
            'nouvelle_mensualite' => 'decimal:2',
            'date_traitement' => 'datetime',
        ];
    }

    public function credit(): BelongsTo
    {
        return $this->belongsTo(Credit::class);
    }

    public function demandeur(): BelongsTo
    {
        return $this->belongsTo(User::class, 'demande_par');
    }

    public function traitePar(): BelongsTo
    {
        return $this->belongsTo(User::class, 'traite_par');
    }

    public function isPending(): bool
    {
        return $this->statut === 'en_attente';
    }
}
