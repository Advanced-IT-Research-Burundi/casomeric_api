<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;

class Configuration extends Model
{
    use HasFactory;

    /**
     * The attributes that are mass assignable.
     *
     * @var array
     */
    protected $fillable = [
        'cle',
        'valeur',
        'description',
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
        ];
    }

    /** Numeric value of a parameter, or $defaut when the row is missing or not a number. */
    public static function nombre(string $cle, float $defaut = 0.0): float
    {
        $valeur = static::where('cle', $cle)->value('valeur');

        return is_numeric($valeur) ? (float) $valeur : $defaut;
    }
}
