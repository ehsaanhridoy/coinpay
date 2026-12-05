<?php

namespace EhsaanHridoy\CoinPay\Models;

use EhsaanHridoy\CoinPay\Facades\CoinPay;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\MorphTo;

class CoinPayInvoice extends Model
{
    protected $guarded = ['id'];

    public function getTable(): string
    {
        return (string) config('coin-pay.table_name', parent::getTable());
    }

    protected function casts(): array
    {
        return [
            'base_amount' => 'decimal:6',
            'expected_amount' => 'decimal:6',
            'received_amount' => 'decimal:6',
            'credited_amount' => 'decimal:6',
            'exchange_rate' => 'decimal:6',
            'expires_at' => 'datetime',
            'approved_at' => 'datetime',
            'metadata' => 'array',
        ];
    }

    public function payable(): MorphTo
    {
        return $this->morphTo();
    }

    public function isExpired(): bool
    {
        return $this->expires_at !== null && $this->expires_at->isPast();
    }

    public function isApproved(): bool
    {
        return $this->status === 'approved';
    }

    public function isPending(): bool
    {
        return $this->status === 'pending';
    }

    public function explorerTxUrl(): ?string
    {
        if (empty($this->tx_hash)) {
            return null;
        }

        return CoinPay::network($this->network)->getExplorerTxUrl($this->tx_hash);
    }

    public function explorerAddressUrl(): string
    {
        return CoinPay::network($this->network)->getExplorerAddressUrl($this->wallet_address);
    }

    public function scopePending(Builder $query): Builder
    {
        return $query->where('status', 'pending');
    }

    public function scopeApproved(Builder $query): Builder
    {
        return $query->where('status', 'approved');
    }

    public function scopeForNetwork(Builder $query, string $network): Builder
    {
        return $query->where('network', $network);
    }
}
