<?php

namespace EhsaanHridoy\CoinPay\Console\Commands;

use EhsaanHridoy\CoinPay\CoinPayManager;
use Illuminate\Console\Command;
use Throwable;

class VerifyCoinPayInvoicesCommand extends Command
{
    protected $signature = 'coin-pay:verify {--limit=40 : Maximum pending invoices to check per run}';

    protected $description = 'Verify pending CoinPay blockchain invoices (BEP-20, TRC-20, Litecoin) and auto-credit confirmed deposits';

    public function handle(CoinPayManager $coinPay): int
    {
        $limit = max(1, (int) $this->option('limit'));
        $modelClass = $coinPay->invoiceModel();

        $pendingInvoices = $modelClass::query()
            ->where('status', 'pending')
            ->orderBy('id')
            ->limit($limit)
            ->get();

        $approved = 0;
        foreach ($pendingInvoices as $invoice) {
            try {
                $res = $coinPay->checkInvoice($invoice);
                if (($res['status'] ?? '') === 'approved') {
                    $approved++;
                }
            } catch (Throwable) {
                continue;
            }
        }

        $this->info("CoinPay checked {$pendingInvoices->count()} pending invoice(s); {$approved} newly approved.");

        return self::SUCCESS;
    }
}
