<?php

namespace App\Models;

use App\Filters\OrderFilters;
use App\Builders\Order\OrderBuilder;
use Essa\APIToolKit\Filters\Filterable;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Deligoez\LaravelModelHashId\Traits\HasHashId;
use Deligoez\LaravelModelHashId\Traits\HasHashIdRouting;
use Illuminate\Database\Eloquent\SoftDeletes;


class Order extends Model
{
    use HasFactory, Filterable, HasHashId, HasHashIdRouting, SoftDeletes;

    protected string $default_filters = OrderFilters::class;

    /**
     * Mass-assignable attributes.
     *
     * @var array
     */
    protected $guarded = [];

    public function entity()
    {
        return $this->belongsTo(Entity::class);
    }

    public function transactions()
    {
        return $this->hasMany(Transaction::class);
    }

    public function validatedBy()
    {
        return $this->belongsTo(User::class, 'validated_by');
    }

    public function cancelledBy()
    {
        return $this->belongsTo(User::class, 'cancelled_by');
    }

    public function rejectedBy()
    {
        return $this->belongsTo(User::class, 'rejected_by');
    }

    public function status()
    {
        return $this->belongsTo(Status::class);
    }

    public function createdBy()
    {
        return $this->belongsTo(User::class, 'created_by');
    }

    public function updatedBy()
    {
        return $this->belongsTo(User::class, 'updated_by');
    }

    public function deletedBy()
    {
        return $this->belongsTo(User::class, 'deleted_by');
    }

    /**
     * Montants HT / TVA / TTC pour une quantité de crédits, selon les paramètres
     * actuels `credit_cost` et `tax_rate` (mis en cache pour la requête).
     *
     * @return array{amount_excluding_tax: float, amount_tax: float, amount: float}
     */
    public static function computeAmounts(?int $quantity): array
    {
        static $settings = null;

        $settings ??= AppSetting::whereIn('code', ['credit_cost', 'tax_rate'])->pluck('value', 'code');

        $amountExcludingTax = (float) $settings['credit_cost'] * ($quantity ?? 0);
        // $amountTax = $amountExcludingTax * (float) $settings['tax_rate'] / 100;
        $amountTax = 0;

        return [
            'amount_excluding_tax' => $amountExcludingTax,
            'amount_tax' => $amountTax,
            'amount' => $amountExcludingTax + $amountTax,
        ];
    }

    public function newEloquentBuilder($query): OrderBuilder
    {
        return new OrderBuilder($query);
    }
}
