<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

class Order extends Model
{
    use HasFactory;

    public const UPDATED_AT = null;

    protected $fillable = [
        'customer_id',
        'shop_id',
        'shop_service_id',
        'service_mode',
        'pickup_address',
        'delivery_address',
        'number_of_loads',
        'unit_price',
        'pickup_datetime',
        'delivery_datetime',
        'total_price',
        'status',
        'payment_method',
        'payment_status',
        'shop_rating',
        'rated_at',
    ];

    protected function casts(): array
    {
        return [
            'number_of_loads' => 'integer',
            'unit_price' => 'decimal:2',
            'total_price' => 'decimal:2',
            'pickup_datetime' => 'datetime',
            'delivery_datetime' => 'datetime',
            'rated_at' => 'datetime',
        ];
    }

    protected static function booted(): void
    {
        // Keep the agreed price with the order, so later price changes cannot rewrite it.
        static::creating(function (self $order): void {
            $order->unit_price ??= $order->shopService?->price;
        });

        static::created(fn (self $order) => $order->recordStatus(from: null));

        static::updated(function (self $order): void {
            if ($order->wasChanged('status')) {
                $order->recordStatus(from: $order->getOriginal('status'));
            }
        });
    }

    public function customer(): BelongsTo
    {
        return $this->belongsTo(User::class, 'customer_id');
    }

    public function shop(): BelongsTo
    {
        // Customers can still open past orders from shops that have left the platform.
        return $this->belongsTo(Shop::class)->withTrashed();
    }

    public function shopService(): BelongsTo
    {
        // Past orders still need the details of services the shop no longer offers.
        return $this->belongsTo(ShopService::class)->withTrashed();
    }

    public function statusHistory(): HasMany
    {
        return $this->hasMany(OrderStatusHistory::class);
    }

    /**
     * Revenue is money actually received: paid orders the shop did not reject.
     */
    public function scopeRevenue(Builder $query): void
    {
        $query->where('payment_status', 'paid')->where('status', '!=', 'rejected');
    }

    /**
     * Money still owed to the shop. Rejected orders are never collected.
     */
    public function scopeOutstanding(Builder $query): void
    {
        $query->where('payment_status', 'unpaid')->where('status', '!=', 'rejected');
    }

    private function recordStatus(?string $from): void
    {
        $this->statusHistory()->create([
            'from_status' => $from,
            'to_status' => $this->status,
            'changed_by_user_id' => auth()->id(),
            'changed_at' => now(),
        ]);
    }
}
