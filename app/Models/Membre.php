<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class Membre extends Model
{
    use HasFactory;

    /**
     * The attributes that are mass assignable.
     *
     * @var array
     */
    protected $fillable = [
        'user_id',
        'matricule',
        'nom',
        'prenom',
        'email',
        'telephone',
        'categorie_id',
        'statut',
        'date_adhesion',
    ];

    protected $appends = ['full_name'];

    /**
     * Get the attributes that should be cast.
     *
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'id' => 'integer',
            'user_id' => 'integer',
            'categorie_id' => 'integer',
            'date_adhesion' => 'date',
        ];
    }

    protected static function booted(): void
    {
        // Cotisations imported before the member record existed carry only the matricule:
        // attach them to the member as soon as it is created (or its matricule is set).
        static::saved(function (Membre $membre) {
            if ($membre->matricule && ($membre->wasRecentlyCreated || $membre->wasChanged('matricule'))) {
                Cotisation::whereNull('membre_id')
                    ->where('matricule', $membre->matricule)
                    ->update(['membre_id' => $membre->id]);
            }
        });
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    public function categorie(): BelongsTo
    {
        return $this->belongsTo(CategorieMembre::class);
    }

    public function cotisations()
    {
        return $this->hasMany(Cotisation::class);
    }

    public function credits()
    {
        return $this->hasMany(Credit::class);
    }

    public function assistances()
    {
        return $this->hasMany(Assistance::class);
    }

    /**
     * Fiche membre de l'utilisateur connecté. Le membre est identifié par son matricule :
     * c'est cette fiche qui porte le matricule utilisé pour retrouver ses cotisations.
     */
    public static function connecte(): ?self
    {
        $userId = auth()->id();

        return $userId ? self::where('user_id', $userId)->first() : null;
    }

    public function getFullNameAttribute(): string
    {
        return "{$this->nom} {$this->prenom}";
    }
}
