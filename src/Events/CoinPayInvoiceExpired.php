<?php

namespace EhsaanHridoy\CoinPay\Events;

use EhsaanHridoy\CoinPay\Models\CoinPayInvoice;
use Illuminate\Foundation\Events\Dispatchable;
use Illuminate\Queue\SerializesModels;

class CoinPayInvoiceExpired
{
    use Dispatchable, SerializesModels;

    public function __construct(
        public CoinPayInvoice $invoice,
    ) {}
}
