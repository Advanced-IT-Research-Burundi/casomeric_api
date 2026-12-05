<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class Cotisation extends Model
{
    use HasFactory;

    protected $with = ['membre'];

    protected $appends = ['source', 'membre_nom'];

    /**
     * The attributes that are mass assignable.
     *
     * @var array
     */
    protected $fillable = [
        'membre_id',
        'matricule',
        'nom',
        'prenom',
        'nomero_dossier',
        'global',
        'regle',
        'restant',
        'retenu',
        'montant',
        'devise',
        'date_paiement',
        'statut',
        'mode_paiement',
        'reference_paiement',
        'is_import',
    ];

    /**
     * Get the attributes that should be cast.
     *
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'id' => 'integer',
            'membre_id' => 'integer',
            'montant' => 'decimal:2',
            'date_paiement' => 'date',
            'is_import' => 'boolean',
        ];
    }

    public function membre(): BelongsTo
    {
        return $this->belongsTo(Membre::class);
    }

    /**
     * Cotisations d'un membre, retrouvées par son matricule. Une cotisation importée
     * avant la création de la fiche membre n'a pas de membre_id, seulement le matricule.
     */
    public function scopeDuMembre($query, Membre $membre)
    {
        return $query->where(function ($q) use ($membre) {
            $q->where('matricule', $membre->matricule)
                ->orWhere('membre_id', $membre->id);
        });
    }

    /** Where the cotisation comes from: the monthly salary-deduction file, or entered in the app. */
    public function getSourceAttribute(): string
    {
        return $this->is_import ? 'importation' : 'application';
    }

    /**
     * Name to show in lists. An imported cotisation may have no member record yet:
     * then the name and matricule from the file are used.
     */
    public function getMembreNomAttribute(): ?string
    {
        $membre = $this->relationLoaded('membre') ? $this->membre : null;
        $nom = $membre
            ? trim(($membre->nom ?? '').' '.($membre->prenom ?? ''))
            : trim(($this->nom ?? '').' '.($this->prenom ?? ''));

        return $nom !== '' ? $nom : null;
    }
}
