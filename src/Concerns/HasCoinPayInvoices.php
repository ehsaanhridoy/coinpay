<?php

namespace Sario\CoinPay\Concerns;

use Illuminate\Database\Eloquent\Relations\MorphMany;
use Sario\CoinPay\Facades\CoinPay;
use Sario\CoinPay\Models\CoinPayInvoice;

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
