<?php

namespace EhsaanHridoy\CoinPay\Events;

use EhsaanHridoy\CoinPay\Models\CoinPayInvoice;
use Illuminate\Foundation\Events\Dispatchable;
use Illuminate\Queue\SerializesModels;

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
