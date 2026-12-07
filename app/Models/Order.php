<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\HasOne;
use Illuminate\Database\Eloquent\SoftDeletes;

class Order extends Model
{
    use SoftDeletes;

    protected $fillable = [
        'ebay_order_id',
        'ebay_order_number',
        'ebay_export_rows',
        'ebay_buyer_username',
        'ebay_buyer_name',
        'ebay_buyer_email',
        'buyer_id',
        'seller_id',
        'ebay_created_at',
        'printify_created_at',
    ];

    protected $casts = [
        'ebay_created_at' => 'datetime',
        'printify_created_at' => 'datetime',
        'ebay_export_rows' => 'array',
        'deleted_at' => 'datetime',
    ];

    /**
     * Row-level visibility: admin = all; seller = own seller_id;
     * group_leader = group sellers UNION own; roleless = none.
     *
     * @param  Builder<Order>  $query
     * @return Builder<Order>
     */
    public function scopeVisibleTo(Builder $query, User $user): Builder
    {
        if ($user->hasRole('admin')) {
            return $query;
        }

        $sellerColumn = $query->qualifyColumn('seller_id');

        if ($user->hasRole('group_leader')) {
            if ($user->sales_group_id === null) {
                return $query->where($sellerColumn, $user->id);
            }

            $allowedSellerIds = User::query()
                ->where('sales_group_id', $user->sales_group_id)
                ->pluck('id')
                ->push($user->id)
                ->map(static fn (mixed $id): int => (int) $id)
                ->unique()
                ->sort()
                ->values()
                ->all();

            if (count($allowedSellerIds) === 1) {
                return $query->where($sellerColumn, $allowedSellerIds[0]);
            }

            return $query->whereIn($sellerColumn, $allowedSellerIds);
        }

        if ($user->hasRole('seller')) {
            return $query->where($sellerColumn, $user->id);
        }

        return $query->whereRaw('0 = 1');
    }

    public function buyer()
    {
        return $this->belongsTo(User::class, 'buyer_id');
    }

    public function seller()
    {
        return $this->belongsTo(User::class, 'seller_id');
    }

    public function deletedBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'deleted_by');
    }

    public function fulfillmentAddress(): HasOne
    {
        return $this->hasOne(OrderFulfillmentAddress::class);
    }

    public function lineItems(): HasMany
    {
        return $this->hasMany(OrderLineItem::class);
    }

    public function importBatchItems(): HasMany
    {
        return $this->hasMany(OrderImportBatchItem::class);
    }

    public function printifyOrder(): HasOne
    {
        return $this->hasOne(PrintifyOrder::class);
    }
}
