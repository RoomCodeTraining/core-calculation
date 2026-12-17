<?php

namespace App\Http\Controllers\API;

use App\Enums\EntityTypeEnum;
use App\Enums\StatusEnum;
use App\Enums\TransactionTypeEnum;
use App\Http\Controllers\Controller;
use App\Http\Requests\DepreciationTable\CreateDepreciationTableRequest;
use App\Http\Requests\DepreciationTable\CreateMarketValueRequest;
use App\Http\Requests\DepreciationTable\CreateTheoricalMarketValueRequest;
use App\Http\Requests\DepreciationTable\CreateTheoricalMarketValueByLabelsRequest;
use App\Http\Requests\DepreciationTable\UpdateDepreciationTableRequest;
use App\Http\Resources\Calculation\CalculationResource;
use App\Http\Resources\DepreciationTable\DepreciationTableResource;
use App\Http\Resources\Transaction\TransactionResource;
use App\Jobs\GenerateEvaluationReportPdfJob;
use App\Models\Calculation;
use App\Models\DepreciationTable;
use App\Models\Entity;
use App\Models\EntityType;
use App\Models\Price;
use App\Models\Status;
use App\Models\Transaction;
use App\Models\TransactionType;
use App\Models\Usage;
use App\Models\VehicleAge;
use App\Models\VehicleCharacteristic;
use App\Models\VehicleEnergy;
use App\Models\VehicleGenre;
use App\Models\AppSetting;
use App\Models\Brand;
use App\Models\VehicleModel;
use App\Models\VehicleGenreUsage;
use App\Services\MarketValue\MarketValueService;
use App\Support\UniqueReference;
use Carbon\Carbon;
use Essa\APIToolKit\Api\ApiResponse;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\AnonymousResourceCollection;

/**
 * @group Gestion des tableaux de dépréciation
 *
 * APIs pour la gestion des tableaux de dépréciation
 */
class DepreciationTableController extends Controller
{
    use ApiResponse;

    public function __construct()
    {

    }

    /**
     * Lister tous les tableaux de dépréciation
     *
     * @authenticated
     */
    public function index(): AnonymousResourceCollection
    {
        $depreciationTables = DepreciationTable::with('vehicleGenreUsage', 'vehicleGenreUsage.vehicleGenre', 'vehicleGenreUsage.usage', 'vehicleAge', 'status');
        
        if(request()->has('vehicle_genre_usage_id')){
            $depreciationTables = $depreciationTables->where('vehicle_genre_usage_id', VehicleGenreUsage::keyFromHashId(request()->vehicle_genre_usage_id));
        }

        $depreciationTables = $depreciationTables->latest('created_at')->useFilters()->dynamicPaginate();

        return DepreciationTableResource::collection($depreciationTables);
    }

    /**
     * Calculer la valeur vénale théorique d'un véhicule par le public
     *
     * @unauthenticated
     */
    public function calculate_theoretical_market_value_public(CreateTheoricalMarketValueRequest $request): JsonResponse
    {
        // $credit = Transaction::where('entity_id', auth()->user()->entity_id)->where('status_id', Status::where('code', StatusEnum::PERFORMED)->first()->id)->sum('quantity') - Calculation::where('entity_id', auth()->user()->entity_id)->where('status_id', Status::where('code', StatusEnum::SUCCESS)->first()->id)->count();

        // $entity_type = EntityType::where('id',Entity::where('id', auth()->user()->entity_id)->first()->entity_type_id)->first();

        // if($credit < 0 && $entity_type->code == EntityTypeEnum::ORGANIZATION->value){
        //     return $this->responseUnprocessable('Vous n\'avez pas assez de crédit pour effectuer cette action');
        // }

        $vehicleCharacteristic = VehicleCharacteristic::with('vehicleEnergy', 'vehicleGenreUsages', 'vehicleGenreUsages.vehicleGenre', 'vehicleGenreUsages.usage')->findOrFail($request->vehicle_characteristic_id);
        $vehicleGenreUsage = VehicleGenreUsage::with('vehicleGenre', 'usage')->where('vehicle_genre_id', $request->vehicle_genre_id)->where('usage_id', $request->usage_id)->first();

        if (! $vehicleGenreUsage) {
            return $this->responseUnprocessable('Aucun genre/usage de véhicule associé à cette caractéristique');
        }
        $price = Price::find($request->price_id);
        if(!$price){
            return $this->responseUnprocessable('Le prix de la caractéristique du véhicule est requis');
        }
        $vehicle_new_value = $price?->value ?? 0;
        $marketValueService = app(MarketValueService::class);
        $result = $marketValueService->calculateTheoreticalMarketValue($vehicleGenreUsage->id, $vehicleCharacteristic->vehicle_energy_id, $vehicle_new_value, $request->vehicle_mileage, $request->first_entry_into_circulation_date, $request->expertise_date);
        $result = $this->buildEvaluation($result, $request->vehicle_mileage, $request->market_incidence_rate);

        if ($result === null) {
            return $this->responseUnprocessable('Impossible de calculer la dépreciation de ce usage de véhicle');
        }

        $calculation = Calculation::with('entity', 'vehicleCharacteristic', 'vehicleCharacteristic.vehicleEnergy', 'vehicleCharacteristic.vehicleGenreUsages', 'vehicleCharacteristic.vehicleGenreUsages.vehicleGenre', 'vehicleCharacteristic.vehicleGenreUsages.usage')->create([
            'reference' => UniqueReference::for(Calculation::class, 'EV-'.date('YmdHis')),
            'license_plate' => $request->license_plate,
            'mileage' => $request->vehicle_mileage,
            'serial_number' => $request->serial_number,
            'first_entry_into_circulation_date' => $request->first_entry_into_circulation_date,
            'calculation_date' => $request->expertise_date,
            'insured' => $request->insured,
            'evaluation' => json_encode($result),
            'vehicle_characteristic_id' => $vehicleCharacteristic->id,
            'entity_id' => auth()->user()?->entity_id ?? null,
            'status_id' => Status::where('code', StatusEnum::SUCCESS)->first()->id,
            'created_by' => auth()->user()?->id ?? null,
            'updated_by' => auth()->user()?->id ?? null,
        ]);

        $calculation = Calculation::with('entity', 'vehicleCharacteristic', 'vehicleCharacteristic.vehicleEnergy', 'vehicleCharacteristic.vehicleGenreUsages', 'vehicleCharacteristic.vehicleGenreUsages.vehicleGenre', 'vehicleCharacteristic.vehicleGenreUsages.usage')->where('id', $calculation->id)->first();

        dispatch(new GenerateEvaluationReportPdfJob($calculation, $vehicleGenreUsage));

        $transaction = Transaction::create([
            'reference' => UniqueReference::for(Transaction::class, 'TR-'.date('YmdHis')),
            'transaction_type_id' => TransactionType::where('code', TransactionTypeEnum::DEPOSIT)->first()->id,
            'quantity' => 1,
            'amount' => AppSetting::where('code', 'credit_cost')->first()->value ?? config('services.settings.transaction_cost', 100),
            'description' => 'Calcul de la valeur vénale théorique',
            'calculation_id' => $calculation->id,
            'status_id' => Status::where('code', StatusEnum::PENDING)->first()->id,
        ]);

        return $this->responseSuccess('DepreciationTable created successfully', new TransactionResource($transaction));
    }

    /**
     * Calculer la valeur vénale théorique d'un véhicule
     *
     * @authenticated
     */
    public function calculate_theoretical_market_value(CreateTheoricalMarketValueRequest $request): JsonResponse
    {
        $credit = Transaction::where('entity_id', auth()->user()->entity_id)->where('status_id', Status::where('code', StatusEnum::PERFORMED)->first()->id)->sum('quantity') - Calculation::where('entity_id', auth()->user()->entity_id)->where('status_id', Status::where('code', StatusEnum::SUCCESS)->first()->id)->count();

        $entity_type = EntityType::where('id',Entity::where('id', auth()->user()->entity_id)->first()->entity_type_id)->first();

        if($credit < 0 && $entity_type->code == EntityTypeEnum::ORGANIZATION->value){
            return $this->responseUnprocessable('Vous n\'avez pas assez de crédit pour effectuer cette action');
        }

        $vehicleCharacteristic = VehicleCharacteristic::with('vehicleEnergy', 'vehicleGenreUsages', 'vehicleGenreUsages.vehicleGenre', 'vehicleGenreUsages.usage')->findOrFail($request->vehicle_characteristic_id);
        $vehicleGenreUsage = VehicleGenreUsage::with('vehicleGenre', 'usage')->where('vehicle_genre_id', $request->vehicle_genre_id)->where('usage_id', $request->usage_id)->first();

        if (! $vehicleGenreUsage) {
            return $this->responseUnprocessable('Aucun genre/usage de véhicule associé à cette caractéristique');
        }
        $price = Price::find($request->price_id);
        if(!$price){
            return $this->responseUnprocessable('Le prix de la caractéristique du véhicule est requis');
        }
        $vehicle_new_value = $price?->value ?? 0;
        $marketValueService = app(MarketValueService::class);
        $result = $marketValueService->calculateTheoreticalMarketValue($vehicleGenreUsage->id, $vehicleCharacteristic->vehicle_energy_id, $vehicle_new_value, $request->vehicle_mileage, $request->first_entry_into_circulation_date, $request->expertise_date);
        $result = $this->buildEvaluation($result, $request->vehicle_mileage, $request->market_incidence_rate);

        if ($result === null) {
            return $this->responseUnprocessable('Impossible de calculer la dépreciation de ce usage de véhicle');
        }

        $calculation = Calculation::with('entity', 'vehicleCharacteristic', 'vehicleCharacteristic.vehicleEnergy', 'vehicleCharacteristic.vehicleGenreUsages', 'vehicleCharacteristic.vehicleGenreUsages.vehicleGenre', 'vehicleCharacteristic.vehicleGenreUsages.usage')->create([
            'reference' => UniqueReference::for(Calculation::class, 'EV-'.date('YmdHis')),
            'license_plate' => $request->license_plate,
            'mileage' => $request->vehicle_mileage,
            'serial_number' => $request->serial_number,
            'first_entry_into_circulation_date' => $request->first_entry_into_circulation_date,
            'calculation_date' => $request->expertise_date,
            'insured' => $request->insured,
            'evaluation' => json_encode($result),
            'vehicle_characteristic_id' => $vehicleCharacteristic->id,
            'entity_id' => auth()->user()->entity_id,
            'status_id' => Status::where('code', StatusEnum::SUCCESS)->first()->id,
            'created_by' => auth()->user()->id,
            'updated_by' => auth()->user()->id,
        ]);

        $calculation = Calculation::with('entity', 'vehicleCharacteristic', 'vehicleCharacteristic.vehicleEnergy', 'vehicleCharacteristic.vehicleGenreUsages', 'vehicleCharacteristic.vehicleGenreUsages.vehicleGenre', 'vehicleCharacteristic.vehicleGenreUsages.usage')->where('id', $calculation->id)->first();

        dispatch(new GenerateEvaluationReportPdfJob($calculation, $vehicleGenreUsage));

        return $this->responseSuccess('DepreciationTable created successfully', [
            'calculation' => new CalculationResource($calculation),
            'credit' => $entity_type->code == EntityTypeEnum::ORGANIZATION->value ? $credit - 1 : 0,
            'pdf' => url('storage/evaluation_report/'.$calculation->reference.'.pdf?v='.time()),
        ]);
    }

    // /**
    //  * Calculer la valeur vénale d'un véhicule
    //  *
    //  * @authenticated
    //  */
    // public function calculate_market_value(CreateMarketValueRequest $request): JsonResponse
    // {
    //     $year_diff = ceil(Carbon::parse($request->first_entry_into_circulation_date)->diffInYears($request->expertise_date));
    //     $month_diff = ceil(Carbon::parse($request->first_entry_into_circulation_date)->diffInMonths($request->expertise_date));
    //     $usage = VehicleGenre::findOrFail($request->usage_id);
    //     $vehicle_energy = VehicleEnergy::findOrFail($request->vehicle_energy_id);
    //     $vehicle_age = VehicleAge::firstWhere('value', $month_diff);
    //     $depreciation_table = DepreciationTable::where('usage_id', $request->usage_id)->where('vehicle_age_id', $vehicle_age->id)->firstOrFail();

    //     $kilometric_incidence = 0;
    //     $is_up = null;
    //     if ($vehicle_energy->code == 'VE01') {
    //         $kilometric_incidence = ($request->vehicle_mileage - ($usage->max_mileage_essence_per_year * $year_diff)) * 25;
    //     } else {
    //         $kilometric_incidence = ($request->vehicle_mileage - ($usage->max_mileage_diesel_per_year * $year_diff)) * 40;
    //     }

    //     if ($kilometric_incidence > 0) {
    //         $is_up = true;
    //     } else {
    //         $is_up = false;
    //     }

    //     $expertise_date = $request->expertise_date;
    //     $first_entry_into_circulation_date = $request->first_entry_into_circulation_date;
    //     $vehicle_new_value = $request->vehicle_new_value;
    //     $vehicle_age = $vehicle_age->value;
    //     $theorical_depreciation_rate = $depreciation_table->value;
    //     $theorical_vehicle_market_value = $vehicle_new_value - ($vehicle_new_value * $theorical_depreciation_rate / 100);

    //     $moins_value_work = 0;
    //     $market_incidence = $vehicle_new_value * $request->market_incidence_rate / 100;

    //     $vehicle_market_value = $theorical_vehicle_market_value + $market_incidence - $moins_value_work - $kilometric_incidence;




    //     return $this->responseSuccess('DepreciationTable created successfully', [
    //         'expertise_date' => $expertise_date,
    //         'first_entry_into_circulation_date' => $first_entry_into_circulation_date,
    //         'vehicle_new_value' => $vehicle_new_value,
    //         'vehicle_age' => $vehicle_age,
    //         'theorical_depreciation_rate' => $theorical_depreciation_rate,
    //         'theorical_vehicle_market_value' => $theorical_vehicle_market_value,
    //         'moins_value_work' => $moins_value_work,
    //         'is_up' => $is_up,
    //         'kilometric_incidence' => $kilometric_incidence,
    //         'market_incidence' => $market_incidence,
    //         'vehicle_market_value' => $vehicle_market_value,
    //     ]);
    // }

    /**
     * Créer un nouveau tableau de dépréciation
     *
     * @authenticated
     */
    public function store(CreateDepreciationTableRequest $request): JsonResponse
    {
        $depreciationTable = DepreciationTable::create([
            'value' => $request->value,
            'vehicle_genre_usage_id' => $request->vehicle_genre_usage_id,
            'vehicle_age_id' => $request->vehicle_age_id,
            'status_id' => Status::where('code', StatusEnum::ACTIVE)->first()->id,
            'created_by' => auth()->user()->id,
            'updated_by' => auth()->user()->id,
        ]);

        return $this->responseCreated('DepreciationTable created successfully', new DepreciationTableResource($depreciationTable));
    }

    /**
     * Afficher un tableau de dépréciation
     *
     * @authenticated
     */
    public function show($id): JsonResponse
    {
        $depreciationTable = DepreciationTable::with('vehicleGenreUsage', 'vehicleGenreUsage.vehicleGenre', 'vehicleGenreUsage.usage', 'vehicleAge', 'status')->findOrFail(DepreciationTable::keyFromHashId($id));
        return $this->responseSuccess(null, new DepreciationTableResource($depreciationTable));
    }

    /**
     * Mettre à jour un tableau de dépréciation
     *
     * @authenticated
     */
    public function update(UpdateDepreciationTableRequest $request, $id): JsonResponse
    {
        $depreciationTable = DepreciationTable::findOrFail(DepreciationTable::keyFromHashId($id));
        $depreciationTable->update([
            'value' => $request->value,
            'vehicle_genre_usage_id' => $request->vehicle_genre_usage_id,
            'vehicle_age_id' => $request->vehicle_age_id,
            'status_id' => Status::where('code', StatusEnum::ACTIVE)->first()->id,
            'updated_by' => auth()->user()->id,
        ]);

        return $this->responseSuccess('DepreciationTable updated Successfully', new DepreciationTableResource($depreciationTable));
    }

    /**
     * Supprimer un tableau de dépréciation
     *
     * @authenticated
     */
    public function destroy($id): JsonResponse
    {
        $depreciationTable = DepreciationTable::findOrFail(DepreciationTable::keyFromHashId($id));
        // $depreciationTable->delete();

        return $this->responseDeleted();
    }

    /**
     * Calculer la valeur vénale théorique d'un véhicule à partir des libellés
     *
     * Même calcul que calculate_theoretical_market_value, mais le véhicule est
     * désigné par les libellés de la marque, du modèle, du genre, de l'usage et
     * de l'énergie. La valeur à neuf est le prix dont la date est la plus proche
     * de la date de première mise en circulation, parmi les caractéristiques
     * (versions) qui correspondent.
     *
     * @authenticated
     */
    public function calculate_theoretical_market_value_by_labels(CreateTheoricalMarketValueByLabelsRequest $request): JsonResponse
    {
        $credit = Transaction::where('entity_id', auth()->user()->entity_id)->where('status_id', Status::where('code', StatusEnum::PERFORMED)->first()->id)->sum('quantity') - Calculation::where('entity_id', auth()->user()->entity_id)->where('status_id', Status::where('code', StatusEnum::SUCCESS)->first()->id)->count();

        $entity_type = EntityType::where('id',Entity::where('id', auth()->user()->entity_id)->first()->entity_type_id)->first();

        if($credit < 0 && $entity_type->code == EntityTypeEnum::ORGANIZATION->value){
            return $this->responseUnprocessable('Vous n\'avez pas assez de crédit pour effectuer cette action');
        }

        $brand = $this->findByLabel(Brand::query(), $request->brand);
        if (! $brand) {
            return $this->responseUnprocessable("Marque introuvable : {$request->brand}");
        }

        $vehicleModel = $this->findByLabel(VehicleModel::where('brand_id', $brand->id), $request->vehicle_model);
        if (! $vehicleModel) {
            return $this->responseUnprocessable("Modèle introuvable pour la marque {$brand->label} : {$request->vehicle_model}");
        }

        $vehicleGenre = $this->findByLabel(VehicleGenre::query(), $request->vehicle_genre);
        if (! $vehicleGenre) {
            return $this->responseUnprocessable("Genre de véhicule introuvable : {$request->vehicle_genre}");
        }

        $usage = $this->findByLabel(Usage::query(), $request->usage);
        if (! $usage) {
            return $this->responseUnprocessable("Usage introuvable : {$request->usage}");
        }

        $vehicleEnergy = $this->findByLabel(VehicleEnergy::query(), $request->vehicle_energy);
        if (! $vehicleEnergy) {
            return $this->responseUnprocessable("Énergie introuvable : {$request->vehicle_energy}");
        }

        $vehicleGenreUsage = VehicleGenreUsage::with('vehicleGenre', 'usage')->where('vehicle_genre_id', $vehicleGenre->id)->where('usage_id', $usage->id)->first();
        if (! $vehicleGenreUsage) {
            return $this->responseUnprocessable("L'usage {$usage->label} n'est pas défini pour le genre {$vehicleGenre->label}");
        }

        $vehicleCharacteristicIds = VehicleCharacteristic::where('vehicle_model_id', $vehicleModel->id)
            ->where('vehicle_energy_id', $vehicleEnergy->id)
            ->whereHas('vehicleGenreUsages', fn ($query) => $query->where('vehicle_genre_usages.id', $vehicleGenreUsage->id))
            ->pluck('id');

        if ($vehicleCharacteristicIds->isEmpty()) {
            return $this->responseUnprocessable("Aucune caractéristique pour {$brand->label} {$vehicleModel->label} ({$vehicleEnergy->label}, {$vehicleGenre->label} / {$usage->label})");
        }

        // Prix le plus proche de la date de mise en circulation ; à écart égal, le plus récent.
        $circulationDate = Carbon::parse($request->first_entry_into_circulation_date);
        $price = Price::whereIn('vehicle_characteristic_id', $vehicleCharacteristicIds)
            ->whereNotNull('date')
            ->where('value', '>', 0)
            ->get()
            ->sortBy([
                fn ($a, $b) => abs($circulationDate->diffInDays($a->date)) <=> abs($circulationDate->diffInDays($b->date)),
                fn ($a, $b) => Carbon::parse($b->date) <=> Carbon::parse($a->date),
            ])
            ->first();

        if (! $price) {
            return $this->responseUnprocessable("Aucun prix enregistré pour {$brand->label} {$vehicleModel->label} ({$vehicleEnergy->label})");
        }

        $vehicleCharacteristic = VehicleCharacteristic::findOrFail($price->vehicle_characteristic_id);

        $marketValueService = app(MarketValueService::class);
        $result = $marketValueService->calculateTheoreticalMarketValue($vehicleGenreUsage->id, $vehicleEnergy->id, $price->value, $request->vehicle_mileage, $request->first_entry_into_circulation_date, $request->expertise_date);
        $result = $this->buildEvaluation($result, $request->vehicle_mileage, $request->market_incidence_rate);

        if ($result === null) {
            return $this->responseUnprocessable('Impossible de calculer la dépreciation de ce usage de véhicle');
        }

        $calculation = Calculation::create([
            'reference' => UniqueReference::for(Calculation::class, 'EV-'.date('YmdHis')),
            'license_plate' => $request->license_plate,
            'mileage' => $request->vehicle_mileage,
            'serial_number' => $request->serial_number,
            'first_entry_into_circulation_date' => $request->first_entry_into_circulation_date,
            'calculation_date' => $request->expertise_date,
            'insured' => $request->insured,
            'evaluation' => json_encode($result),
            'vehicle_characteristic_id' => $vehicleCharacteristic->id,
            'entity_id' => auth()->user()->entity_id,
            'status_id' => Status::where('code', StatusEnum::SUCCESS)->first()->id,
            'created_by' => auth()->user()->id,
            'updated_by' => auth()->user()->id,
        ]);

        $calculation = Calculation::with('entity', 'vehicleCharacteristic', 'vehicleCharacteristic.vehicleEnergy', 'vehicleCharacteristic.vehicleGenreUsages', 'vehicleCharacteristic.vehicleGenreUsages.vehicleGenre', 'vehicleCharacteristic.vehicleGenreUsages.usage')->where('id', $calculation->id)->first();

        // dispatch(new GenerateEvaluationReportPdfJob($calculation, $vehicleGenreUsage));

        return $this->responseSuccess('DepreciationTable created successfully', [
            'vehicle_market_value' => $result['vehicle_market_value'],
            'price' => (float) $price->value,
            // Solde après ce calcul (dépôts effectués - calculs réussis).
            'remaining_credit' => Entity::find(auth()->user()->entity_id)?->credit(),
        ]);
    }

    /**
     * Recherche par libellé, insensible à la casse et aux espaces en bord ;
     * le code est accepté en repli (ex. « VE01 » pour l'énergie).
     */
    private function findByLabel($query, string $value)
    {
        $value = mb_strtolower(trim($value));

        return $query->where(function ($q) use ($value) {
            $q->whereRaw('LOWER(TRIM(label)) = ?', [$value])
                ->orWhereRaw('LOWER(code) = ?', [$value]);
        })->first();
    }

    /**
     * Applique au résultat du MarketValueService l'incidence kilométrique et
     * l'incidence marché, puis calcule le taux et la valeur vénale finale.
     * Renvoie null si le taux de dépréciation théorique n'est pas calculable.
     */
    private function buildEvaluation($result, $vehicle_mileage, $market_incidence_rate_input): ?array
    {
        $result = (object) $result;

        if($result->theorical_depreciation_rate <= 0)
        {
            return null;
        }

        $kilometric_incidence = 0;
        $is_up = null;
        if ($result->vehicle_energy->code == 'VE01') {
            $max_mileage_essence_per_month = $result->vehicle_genre_usage->max_mileage_essence_per_year ? $result->vehicle_genre_usage->max_mileage_essence_per_year / 12 : $result->vehicle_genre_usage->vehicleGenre->max_mileage_essence_per_year / 12;
            $kilometric_incidence = (($max_mileage_essence_per_month * $result->month_diff) - $vehicle_mileage) * 25;
        } else {
            $max_mileage_diesel_per_month = $result->vehicle_genre_usage->max_mileage_diesel_per_year ? $result->vehicle_genre_usage->max_mileage_diesel_per_year / 12 : $result->vehicle_genre_usage->vehicleGenre->max_mileage_diesel_per_year / 12;
            $kilometric_incidence = (($max_mileage_diesel_per_month * $result->month_diff) - $vehicle_mileage) * 40;
        }

        if ($kilometric_incidence > 0) {
            $is_up = true;
        } else {
            $is_up = false;
            $kilometric_incidence = -1 * $kilometric_incidence;
        }

        $market_incidence_rate = $market_incidence_rate_input ?? 0;

        $market_incidence = ceil($result->vehicle_new_value * $market_incidence_rate / 100);

        if($kilometric_incidence > ($result->theorical_vehicle_market_value / 2)){
            $kilometric_incidence = $result->theorical_vehicle_market_value / 2;
        }
        
        $vehicle_market_value = $is_up ? $result->theorical_vehicle_market_value + $market_incidence + $kilometric_incidence : $result->theorical_vehicle_market_value + $market_incidence - $kilometric_incidence;
        $depreciation_rate = $result->vehicle_new_value > 0 ? number_format(100 - ($vehicle_market_value * 100 / $result->vehicle_new_value), 2, ',', '') : 0;
        $depreciation_rate = floatval(str_replace(',', '.', $depreciation_rate));

        return [
            'expertise_date' => $result->expertise_date,
            'first_entry_into_circulation_date' => $result->first_entry_into_circulation_date,
            'vehicle_new_value' => $result->vehicle_new_value,
            'year_diff' => $result->year_diff,
            'month_diff' => $result->month_diff,
            'vehicle_age' => $result->vehicle_age,
            'theorical_depreciation_rate' => $result->theorical_depreciation_rate,
            'theorical_vehicle_market_value' => $result->theorical_vehicle_market_value,
            'is_up' => $is_up,
            'market_incidence_rate' => $market_incidence_rate,
            'market_incidence' => $market_incidence,
            'kilometric_incidence' => $kilometric_incidence,
            'depreciation_rate' => $depreciation_rate,
            'vehicle_market_value' =>  ceil($result->vehicle_new_value - ($result->vehicle_new_value * $depreciation_rate / 100))
        ];
    }
}
