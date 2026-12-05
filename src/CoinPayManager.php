<?php

namespace EhsaanHridoy\CoinPay;

use Closure;
use EhsaanHridoy\CoinPay\Contracts\CryptoNetworkInterface;
use EhsaanHridoy\CoinPay\Contracts\ReceivesCoinPayDeposits;
use EhsaanHridoy\CoinPay\Events\CoinPayDepositApproved;
use EhsaanHridoy\CoinPay\Events\CoinPayInvoiceCreated;
use EhsaanHridoy\CoinPay\Events\CoinPayInvoiceExpired;
use EhsaanHridoy\CoinPay\Exceptions\CoinPayException;
use EhsaanHridoy\CoinPay\Models\CoinPayInvoice;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
use InvalidArgumentException;

class CoinPayManager
{
    /**
     * Registered network driver classes.
     *
     * @var array<string, class-string<CryptoNetworkInterface>>
     */
    protected array $drivers = [];

    /**
     * Instantiated drivers cache.
     *
     * @var array<string, CryptoNetworkInterface>
     */
    protected array $instances = [];

    /**
     * Optional dynamic configuration resolver (e.g., to pull wallet/API settings from a DB settings table).
     */
    protected ?Closure $configResolver = null;

    /**
     * Optional custom balance crediting callback executed inside the atomic approval transaction.
     */
    protected ?Closure $creditCallback = null;

    public function __construct()
    {
        $configuredDrivers = (array) config('coin-pay.drivers', []);
        foreach ($configuredDrivers as $key => $class) {
            $this->drivers[(string) $key] = $class;
        }
    }

    /**
     * Register a custom configuration resolver so apps with database settings can override config('coin-pay.*').
     * Signature: fn (string $key, mixed $default): mixed
     */
    public function resolveConfigUsing(Closure $resolver): self
    {
        $this->configResolver = $resolver;
        $this->instances = [];

        return $this;
    }

    /**
     * Register a custom callback to credit user wallets inside the atomic approval transaction.
     * Signature: fn (?Model $payable, float $creditedAmount, CoinPayInvoice $invoice): void
     */
    public function creditUsing(Closure $callback): self
    {
        $this->creditCallback = $callback;

        return $this;
    }

    /**
     * Read a CoinPay setting using the custom resolver first, falling back to config('coin-pay.*').
     */
    public function getSetting(string $key, mixed $default = null): mixed
    {
        $configValue = config("coin-pay.{$key}", $default);

        if ($this->configResolver !== null) {
            $resolved = ($this->configResolver)($key, $configValue);

            return $resolved ?? $configValue;
        }

        return $configValue;
    }

    /**
     * @return class-string<CoinPayInvoice>
     */
    public function invoiceModel(): string
    {
        /** @var class-string<CoinPayInvoice> $model */
        $model = (string) config('coin-pay.invoice_model', CoinPayInvoice::class);

        return $model;
    }

    /**
     * Register or override a blockchain network driver at runtime.
     *
     * @param  class-string<CryptoNetworkInterface>  $class
     */
    public function registerNetwork(string $key, string $class): self
    {
        $this->drivers[$key] = $class;
        unset($this->instances[$key]);

        return $this;
    }

    public function network(string $key): CryptoNetworkInterface
    {
        if (! isset($this->drivers[$key])) {
            throw new InvalidArgumentException("Unsupported CoinPay network: [{$key}].");
        }

        if (! isset($this->instances[$key])) {
            $this->instances[$key] = app($this->drivers[$key]);
        }

        return $this->instances[$key];
    }

    /**
     * Get all enabled & configured blockchain networks.
     *
     * @return array<string, array<string, mixed>>
     */
    public function getAvailableNetworks(): array
    {
        $available = [];

        foreach ($this->drivers as $key => $class) {
            $driver = $this->network($key);
            if ($driver->isConfigured()) {
                $available[$key] = [
                    'key' => $driver->getNetworkKey(),
                    'name' => $driver->getNetworkName(),
                    'currency' => $driver->getCurrency(),
                    'wallet_address' => $driver->getWalletAddress(),
                    'contract_address' => $driver->getContractAddress(),
                ];
            }
        }

        return $available;
    }

    public function isEnabled(): bool
    {
        if (! (bool) $this->getSetting('enabled', true)) {
            return false;
        }

        return $this->getAvailableNetworks() !== [];
    }

    /**
     * Normalize transaction hash to lowercase canonical hex format so case differences never bypass replay checks.
     */
    public static function normalizeTxHash(string $networkKey, string $txHash): string
    {
        $clean = trim($txHash);
        if ($clean === '') {
            return '';
        }

        $lower = strtolower($clean);

        if ($networkKey === 'bep20') {
            return str_starts_with($lower, '0x') ? $lower : '0x'.$lower;
        }

        return str_starts_with($lower, '0x') ? substr($lower, 2) : $lower;
    }

    /**
     * Preload claimed approved transaction hashes for a batch of candidate hashes in one SQL query.
     *
     * @param  array<int, string>  $hashes
     * @return array<string, int>
     */
    public function getClaimedHashLookup(array $hashes): array
    {
        $unique = array_values(array_unique(array_filter($hashes)));
        if ($unique === []) {
            return [];
        }

        $modelClass = $this->invoiceModel();

        return $modelClass::query()
            ->whereIn('tx_hash', $unique)
            ->where('status', 'approved')
            ->pluck('tx_hash')
            ->map(fn ($h): string => strtolower((string) $h))
            ->flip()
            ->all();
    }

    /**
     * Generate a collision-free micro-offset expected amount on the given network.
     */
    public function calculateUniqueAmount(string $networkKey, float $baseAmount): float
    {
        $driver = $this->network($networkKey);
        $modelClass = $this->invoiceModel();
        $graceMinutes = max(1, (int) $this->getSetting('grace_period_minutes', 3));
        $reservationMinutes = max(15, (int) $this->getSetting('offset_reservation_minutes', 120));

        if ($networkKey === 'ltc') {
            $rate = method_exists($driver, 'getLtcRate') ? (float) $driver->getLtcRate() : 65.00;
            if ($rate <= 0) {
                $rate = 65.00;
            }

            $baseLtc = (float) number_format($baseAmount / $rate, 6, '.', '');

            $activeAmounts = $modelClass::query()
                ->where('network', 'ltc')
                ->where(function ($q) use ($graceMinutes, $reservationMinutes): void {
                    $q->where(function ($sub) use ($graceMinutes): void {
                        $sub->where('status', 'pending')
                            ->where('expires_at', '>', now()->subMinutes($graceMinutes));
                    })->orWhere('created_at', '>=', now()->subMinutes($reservationMinutes));
                })
                ->whereBetween('expected_amount', [$baseLtc, $baseLtc + 0.003000])
                ->pluck('expected_amount')
                ->map(fn ($v): string => number_format((float) $v, 6, '.', ''))
                ->all();

            $tiers = [
                range(1, 25),
                range(26, 50),
                range(51, 75),
                range(76, 100),
                range(101, 150),
                range(151, 200),
            ];

            foreach ($tiers as $tier) {
                shuffle($tier);
                foreach ($tier as $offset) {
                    $candidate = number_format($baseLtc + ($offset * 0.000010), 6, '.', '');
                    if (! in_array($candidate, $activeAmounts, true)) {
                        return (float) $candidate;
                    }
                }
            }

            throw new CoinPayException('All Litecoin micro-offset slots for this amount are currently reserved. Try a slightly different USD amount.');
        }

        $activeAmounts = $modelClass::query()
            ->where('network', $networkKey)
            ->where(function ($q) use ($graceMinutes, $reservationMinutes): void {
                $q->where(function ($sub) use ($graceMinutes): void {
                    $sub->where('status', 'pending')
                        ->where('expires_at', '>', now()->subMinutes($graceMinutes));
                })->orWhere('created_at', '>=', now()->subMinutes($reservationMinutes));
            })
            ->whereBetween('expected_amount', [$baseAmount, $baseAmount + 1.99])
            ->pluck('expected_amount')
            ->map(fn ($v): string => number_format((float) $v, 2, '.', ''))
            ->all();

        $tiers = [
            range(1, 25),
            range(26, 50),
            range(51, 75),
            range(76, 99),
            range(101, 149),
            range(151, 199),
        ];

        foreach ($tiers as $tier) {
            shuffle($tier);
            foreach ($tier as $offset) {
                $candidate = number_format($baseAmount + ($offset * 0.01), 2, '.', '');
                if (! in_array($candidate, $activeAmounts, true)) {
                    return (float) $candidate;
                }
            }
        }

        throw new CoinPayException('All deposit micro-offset slots for this amount are currently reserved. Please enter a slightly different amount.');
    }

    /**
     * Create a new Direct Crypto deposit invoice under an atomic lock.
     *
     * @param  array<string, mixed>  $metadata
     */
    public function createInvoice(
        string $networkKey,
        float $baseAmount,
        ?Model $payable = null,
        array $metadata = [],
    ): CoinPayInvoice {
        $driver = $this->network($networkKey);

        if (! $driver->isConfigured()) {
            throw new CoinPayException("Network [{$driver->getNetworkName()}] is not enabled or configured.");
        }

        if ($baseAmount <= 0) {
            throw new InvalidArgumentException('Invoice base amount must be greater than zero.');
        }

        $lock = Cache::lock("coinpay_invoice_alloc_{$networkKey}", 10);

        /** @var CoinPayInvoice $invoice */
        $invoice = $lock->block(5, function () use ($networkKey, $baseAmount, $payable, $metadata, $driver): CoinPayInvoice {
            $expectedAmount = $this->calculateUniqueAmount($networkKey, $baseAmount);

            $defaultExpiry = (int) $this->getSetting('default_expiry_minutes', 30);
            $expiryMinutes = (int) $this->getSetting("networks.{$networkKey}.expiry_minutes", $defaultExpiry);
            if ($expiryMinutes <= 0) {
                $expiryMinutes = 30;
            }

            $prefix = strtoupper((string) $this->getSetting('reference_prefix', 'CP'));
            $referenceId = $prefix.'-'.strtoupper($networkKey).'-'.strtoupper(Str::random(8));

            $exchangeRate = null;
            if ($networkKey === 'ltc' && method_exists($driver, 'getLtcRate')) {
                $exchangeRate = (float) $driver->getLtcRate();
            }

            $modelClass = $this->invoiceModel();

            return $modelClass::query()->create([
                'payable_type' => $payable?->getMorphClass(),
                'payable_id' => $payable?->getKey(),
                'user_id' => $payable !== null && is_numeric($payable->getKey()) ? (int) $payable->getKey() : null,
                'reference_id' => $referenceId,
                'network' => $networkKey,
                'currency' => $driver->getCurrency(),
                'wallet_address' => (string) $driver->getWalletAddress(),
                'contract_address' => $driver->getContractAddress() ?: null,
                'base_amount' => $baseAmount,
                'expected_amount' => $expectedAmount,
                'exchange_rate' => $exchangeRate,
                'status' => 'pending',
                'expires_at' => now()->addMinutes($expiryMinutes),
                'metadata' => $metadata ?: null,
            ]);
        });

        event(new CoinPayInvoiceCreated($invoice));

        return $invoice;
    }

    /**
     * Check a pending invoice against blockchain RPCs / explorers.
     *
     * @return array{status: string, paid: bool, message: string, tx_hash?: ?string, amount?: float}
     */
    public function checkInvoice(CoinPayInvoice $invoice): array
    {
        if ($invoice->isApproved()) {
            return [
                'status' => 'approved',
                'paid' => true,
                'message' => 'Payment already confirmed and credited!',
                'tx_hash' => $invoice->tx_hash,
                'amount' => (float) $invoice->credited_amount,
            ];
        }

        $graceMinutes = max(1, (int) $this->getSetting('grace_period_minutes', 3));

        if ($invoice->isExpired()) {
            $gracePast = $invoice->expires_at !== null && $invoice->expires_at->copy()->addMinutes($graceMinutes)->isPast();
            if ($gracePast) {
                if ($invoice->isPending()) {
                    $invoice->update(['status' => 'expired']);
                    event(new CoinPayInvoiceExpired($invoice));
                }

                return [
                    'status' => 'expired',
                    'paid' => false,
                    'message' => 'Invoice has expired.',
                ];
            }
        }

        $driver = $this->network($invoice->network);
        $until = $invoice->expires_at !== null
            ? $invoice->expires_at->copy()->addMinutes($graceMinutes)
            : now()->addMinutes($graceMinutes);

        $tx = $driver->findIncomingTransaction(
            $invoice->wallet_address,
            (float) $invoice->expected_amount,
            $invoice->created_at ?? now()->subMinutes(30),
            $until
        );

        if ($tx !== null && (float) ($tx['amount'] ?? 0) > 0) {
            return $this->approveInvoice(
                $invoice,
                (string) $tx['tx_hash'],
                (float) $tx['amount'],
                $tx['from'] ?? null
            );
        }

        return [
            'status' => 'pending',
            'paid' => false,
            'message' => 'Waiting for confirmed incoming transaction on '.$driver->getNetworkName().'...',
        ];
    }

    /**
     * Approve an invoice atomically, execute wallet credit hooks, and dispatch CoinPayDepositApproved.
     * Strictly rejects zero-value ($receivedAmount <= 0) and duplicate transaction hashes!
     *
     * @return array{status: string, paid: bool, message: string, tx_hash?: string, amount?: float}
     */
    public function approveInvoice(
        CoinPayInvoice $invoice,
        string $txHash,
        float $receivedAmount,
        ?string $fromAddress = null,
        ?int $approvedBy = null,
    ): array {
        if ($receivedAmount <= 0) {
            return [
                'status' => 'failed',
                'paid' => false,
                'message' => 'Cannot approve deposit with zero or negative received amount.',
            ];
        }

        $normalizedHash = self::normalizeTxHash($invoice->network, $txHash);
        if ($normalizedHash === '') {
            return [
                'status' => 'failed',
                'paid' => false,
                'message' => 'Valid transaction hash is required.',
            ];
        }

        $modelClass = $this->invoiceModel();

        $result = DB::transaction(function () use ($modelClass, $invoice, $normalizedHash, $receivedAmount, $fromAddress, $approvedBy): array {
            /** @var CoinPayInvoice $locked */
            $locked = $modelClass::query()->whereKey($invoice->getKey())->lockForUpdate()->firstOrFail();

            if ($locked->isApproved()) {
                return [
                    'status' => 'approved',
                    'paid' => true,
                    'message' => 'Payment already confirmed!',
                    'tx_hash' => (string) $locked->tx_hash,
                    'amount' => (float) $locked->credited_amount,
                    'already_approved' => true,
                    'invoice' => $locked,
                ];
            }

            $existingTx = $modelClass::query()
                ->whereRaw('LOWER(tx_hash) = ?', [strtolower($normalizedHash)])
                ->where('id', '!=', $locked->getKey())
                ->where('status', 'approved')
                ->first();

            if ($existingTx !== null) {
                Log::warning('CoinPay duplicate TxHash blocked: '.$normalizedHash, ['invoice_id' => $locked->getKey()]);

                return [
                    'status' => 'failed',
                    'paid' => false,
                    'message' => "Transaction hash already credited to invoice {$existingTx->reference_id}.",
                ];
            }

            $isUsdPegged = in_array(strtoupper($locked->currency), ['USDT', 'USDC', 'USD', 'BUSD'], true);

            if ($isUsdPegged) {
                $creditedAmount = round($receivedAmount, 4);
            } else {
                $exchangeRate = (float) ($locked->exchange_rate ?? 0);
                if ($exchangeRate <= 0 && $locked->network === 'ltc') {
                    $driver = $this->network('ltc');
                    $exchangeRate = method_exists($driver, 'getLtcRate') ? (float) $driver->getLtcRate() : 65.00;
                }

                $baseAmount = (float) $locked->base_amount;
                $calculatedUsd = round($receivedAmount * $exchangeRate, 2);

                if (abs($calculatedUsd - $baseAmount) <= 0.06) {
                    $creditedAmount = $baseAmount;
                } else {
                    $creditedAmount = $calculatedUsd;
                }
            }

            if ($creditedAmount <= 0) {
                return [
                    'status' => 'failed',
                    'paid' => false,
                    'message' => 'Calculated credit amount is too small ($0.00).',
                ];
            }

            $meta = array_merge((array) ($locked->metadata ?? []), array_filter([
                'verified_by' => $approvedBy !== null ? 'admin' : 'blockchain',
                'confirmed_at' => now()->toIso8601String(),
            ]));

            $locked->update([
                'status' => 'approved',
                'received_amount' => $receivedAmount,
                'credited_amount' => $creditedAmount,
                'tx_hash' => $normalizedHash,
                'from_address' => $fromAddress,
                'approved_at' => now(),
                'approved_by' => $approvedBy,
                'metadata' => $meta,
            ]);

            $payable = $locked->payable;

            if ($this->creditCallback !== null) {
                ($this->creditCallback)($payable, $creditedAmount, $locked);
            } elseif ($payable instanceof ReceivesCoinPayDeposits) {
                $payable->creditCoinPayDeposit($creditedAmount, $locked);
            }

            return [
                'status' => 'approved',
                'paid' => true,
                'message' => 'Payment of $'.number_format($creditedAmount, 2).' confirmed and credited!',
                'tx_hash' => $normalizedHash,
                'amount' => $creditedAmount,
                'received_amount' => $receivedAmount,
                'already_approved' => false,
                'invoice' => $locked,
            ];
        });

        if (($result['paid'] ?? false) === true && empty($result['already_approved'])) {
            /** @var CoinPayInvoice $approvedInvoice */
            $approvedInvoice = $result['invoice'];
            event(new CoinPayDepositApproved(
                invoice: $approvedInvoice,
                creditedAmount: (float) $result['amount'],
                receivedAmount: (float) $result['received_amount'],
                txHash: (string) $result['tx_hash'],
            ));
        }

        unset($result['already_approved'], $result['invoice'], $result['received_amount']);

        return $result;
    }

    /**
     * Verify a specific TxHash on-chain and credit the invoice.
     * Supports partial/underpaid deposits when invoked by an administrator ($allowPartial = true).
     *
     * @return array{success: bool, message: string, amount?: float, tx_hash?: string}
     */
    public function verifyTxHash(
        CoinPayInvoice $invoice,
        string $txHash,
        ?int $approvedBy = null,
        bool $allowPartial = true,
    ): array {
        $normalizedHash = self::normalizeTxHash($invoice->network, $txHash);
        if ($normalizedHash === '') {
            return ['success' => false, 'message' => 'Please provide a valid transaction hash.'];
        }

        if ($invoice->isApproved()) {
            return ['success' => false, 'message' => 'This invoice has already been approved.'];
        }

        $modelClass = $this->invoiceModel();
        $existing = $modelClass::query()
            ->whereRaw('LOWER(tx_hash) = ?', [strtolower($normalizedHash)])
            ->where('id', '!=', $invoice->getKey())
            ->where('status', 'approved')
            ->first();

        if ($existing !== null) {
            return [
                'success' => false,
                'message' => "Transaction hash already credited to invoice {$existing->reference_id}.",
            ];
        }

        $driver = $this->network($invoice->network);
        $result = $driver->verifyTxHash(
            $normalizedHash,
            $invoice->wallet_address,
            (float) $invoice->expected_amount,
            $allowPartial
        );

        if (! ($result['success'] ?? false)) {
            return ['success' => false, 'message' => $result['message'] ?? 'Blockchain verification failed.'];
        }

        $maxAgeDays = max(1, (int) $this->getSetting('manual_verify_max_age_days', 7));
        $txTimestamp = isset($result['timestamp']) ? (int) $result['timestamp'] : 0;

        if ($txTimestamp > 0 && $invoice->created_at !== null) {
            $earliestAllowed = $invoice->created_at->copy()->subDays($maxAgeDays)->timestamp;
            if ($txTimestamp < $earliestAllowed) {
                return [
                    'success' => false,
                    'message' => "Rejected: Transaction occurred more than {$maxAgeDays} days before this invoice was created.",
                ];
            }
        }

        $approval = $this->approveInvoice(
            $invoice,
            $normalizedHash,
            (float) $result['amount'],
            $result['from'] ?? null,
            $approvedBy
        );

        return [
            'success' => ($approval['status'] ?? '') === 'approved',
            'message' => $approval['message'] ?? 'Payment verified!',
            'amount' => $approval['amount'] ?? (float) $result['amount'],
            'tx_hash' => $normalizedHash,
        ];
    }
}
