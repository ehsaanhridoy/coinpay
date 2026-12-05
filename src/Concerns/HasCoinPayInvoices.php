<?php

namespace EhsaanHridoy\CoinPay\Concerns;

use EhsaanHridoy\CoinPay\Facades\CoinPay;
use EhsaanHridoy\CoinPay\Models\CoinPayInvoice;
use Illuminate\Database\Eloquent\Relations\MorphMany;

trait HasCoinPayInvoices
{
    public function coinPayInvoices(): MorphMany
    {
        /** @var class-string<CoinPayInvoice> $model */
        $model = CoinPay::invoiceModel();

        return $this->morphMany($model, 'payable');
    }

    /**
     * Create a new direct crypto invoice associated with this model.
     *
     * @param  array<string, mixed>  $metadata
     */
    public function createCoinPayInvoice(string $networkKey, float $baseAmount, array $metadata = []): CoinPayInvoice
    {
        return CoinPay::createInvoice($networkKey, $baseAmount, $this, $metadata);
    }
}
