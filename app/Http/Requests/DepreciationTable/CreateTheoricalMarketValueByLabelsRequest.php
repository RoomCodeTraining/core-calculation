<?php

namespace App\Http\Requests\DepreciationTable;

use Illuminate\Foundation\Http\FormRequest;

/**
 * Calcul de la valeur vénale théorique à partir des libellés
 * (marque, modèle, genre, usage, énergie) au lieu des identifiants.
 */
class CreateTheoricalMarketValueByLabelsRequest extends FormRequest
{
    public function prepareForValidation(): void
    {
        $this->merge([
            'expertise_date' => $this->expertise_date ?: now()->toDateString(),
        ]);
    }

    public function rules(): array
    {
        return [
            'brand' => 'required|string|max:255',
            'vehicle_model' => 'required|string|max:255',
            'vehicle_genre' => 'required|string|max:255',
            'usage' => 'required|string|max:255',
            'vehicle_energy' => 'required|string|max:255',
            'first_entry_into_circulation_date' => 'required|date_format:Y-m-d|before:tomorrow',
            'vehicle_mileage' => 'required|integer|min:0',
            'expertise_date' => 'required|date_format:Y-m-d|after:first_entry_into_circulation_date|before:tomorrow',
            'market_incidence_rate' => 'nullable|numeric',
            'license_plate' => 'nullable|string|max:255',
            'serial_number' => 'nullable|string|max:255',
            'insured' => 'nullable|string|max:255',
        ];
    }

    public function messages(): array
    {
        return [
            'brand.required' => 'La marque est requise.',
            'vehicle_model.required' => 'Le modèle est requis.',
            'vehicle_genre.required' => 'Le genre de véhicule est requis.',
            'usage.required' => 'L\'usage est requis.',
            'vehicle_energy.required' => 'L\'énergie est requise.',
            'first_entry_into_circulation_date.required' => 'La date de première mise en circulation est requise.',
            'first_entry_into_circulation_date.date_format' => 'Le format de la date est invalide (AAAA-MM-JJ).',
            'first_entry_into_circulation_date.before' => 'La date de première mise en circulation doit être avant la date de demain.',
            'vehicle_mileage.required' => 'Le kilométrage du véhicule est requis.',
            'vehicle_mileage.integer' => 'Le kilométrage du véhicule doit être un nombre entier.',
            'vehicle_mileage.min' => 'Le kilométrage du véhicule doit être supérieur ou égal à 0.',
            'expertise_date.date_format' => 'Le format de la date est invalide (AAAA-MM-JJ).',
            'expertise_date.after' => 'La date d\'expertise doit être après la date de première mise en circulation.',
            'expertise_date.before' => 'La date d\'expertise doit être avant la date de demain.',
        ];
    }
}
