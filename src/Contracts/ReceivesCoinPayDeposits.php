<?php

namespace EhsaanHridoy\CoinPay\Contracts;

use EhsaanHridoy\CoinPay\Models\CoinPayInvoice;

interface ReceivesCoinPayDeposits
{
    /**
     * Credit the user/wallet inside the atomic CoinPay database transaction when a deposit is confirmed.
     */
    public function creditCoinPayDeposit(float $creditedAmount, CoinPayInvoice $invoice): void;
}
