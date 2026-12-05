<?php

namespace Sario\CoinPay\Contracts;

use Sario\CoinPay\Models\CoinPayInvoice;

interface ReceivesCoinPayDeposits
{
    /**
     * Credit the user/wallet inside the atomic CoinPay database transaction when a deposit is confirmed.
     */
    public function creditCoinPayDeposit(float $creditedAmount, CoinPayInvoice $invoice): void;
}
