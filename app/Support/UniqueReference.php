<?php

namespace App\Support;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Str;

/**
 * Références horodatées (EV-…, TR-…, ORD…, REF_…) : elles sont précises à la
 * seconde, donc deux créations dans la même seconde entraient en collision avec
 * l'index unique de `reference` (erreur 500).
 *
 * La référence de base est gardée telle quelle si elle est libre ; sinon un
 * suffixe aléatoire de 4 caractères est ajouté (ex. EV-20261217193007-2GLA).
 */
class UniqueReference
{
    /**
     * @param  class-string<Model>  $model  Modèle dont la colonne `reference` est unique
     * @param  string  $base  Référence souhaitée, ex. 'EV-'.date('YmdHis')
     * @param  string  $separator  Séparateur avant le suffixe
     */
    public static function for(string $model, string $base, string $separator = '-'): string
    {
        $reference = $base;

        // withoutGlobalScopes : inclut les lignes supprimées logiquement, qui occupent aussi l'index.
        while ($model::withoutGlobalScopes()->where('reference', $reference)->exists()) {
            $reference = $base.$separator.Str::upper(Str::random(4));
        }

        return $reference;
    }
}
