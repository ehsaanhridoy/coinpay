<?php

namespace Sario\CoinPay\Events;

use Illuminate\Foundation\Events\Dispatchable;
use Illuminate\Queue\SerializesModels;
use Sario\CoinPay\Models\CoinPayInvoice;

class CoinPayDepositApproved
{
    use Dispatchable, SerializesModels;

    public function __construct(
        public CoinPayInvoice $invoice,
        public float $creditedAmount,
        public float $receivedAmount,
        public string $txHash,
    ) {}
}
