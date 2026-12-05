<?php

namespace EhsaanHridoy\CoinPay\Networks;

use Carbon\Carbon;
use EhsaanHridoy\CoinPay\CoinPayManager;
use EhsaanHridoy\CoinPay\Contracts\CryptoNetworkInterface;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Throwable;

class LtcNetwork implements CryptoNetworkInterface
{
    public function __construct(
        protected CoinPayManager $manager,
    ) {}

    public function getNetworkKey(): string
    {
        return 'ltc';
    }

    public function getNetworkName(): string
    {
        return 'Litecoin (LTC)';
    }

    public function getCurrency(): string
    {
        return 'LTC';
    }

    public function isConfigured(): bool
    {
        return (bool) $this->manager->getSetting('networks.ltc.enabled', false)
            && ! empty($this->getWalletAddress());
    }

    public function getWalletAddress(): ?string
    {
        $addr = trim((string) $this->manager->getSetting('networks.ltc.wallet_address', ''));

        return $addr !== '' ? $addr : null;
    }

    public function getContractAddress(): string
    {
        return '';
    }

    public function getExplorerTxUrl(string $txHash): string
    {
        return "https://litecoinspace.org/tx/{$txHash}";
    }

    public function getExplorerAddressUrl(string $walletAddress): string
    {
        return "https://litecoinspace.org/address/{$walletAddress}";
    }

    public function getLtcRate(): float
    {
        $ttl = max(10, (int) $this->manager->getSetting('networks.ltc.rate_cache_seconds', 45));

        return (float) Cache::remember('coinpay_ltc_usd_rate', $ttl, function (): float {
            try {
                $response = Http::timeout(4)->get('https://api.binance.com/api/v3/ticker/price?symbol=LTCUSDT');
                if ($response->successful()) {
                    $price = (float) ($response->json()['price'] ?? 0);
                    if ($price > 0) {
                        return $price;
                    }
                }
            } catch (Throwable $e) {
                Log::warning('CoinPay Binance LTC rate fetch failed: '.$e->getMessage());
            }

            try {
                $response = Http::timeout(4)->get('https://api.coingecko.com/api/v3/simple/price?ids=litecoin&vs_currencies=usd');
                if ($response->successful()) {
                    $price = (float) ($response->json()['litecoin']['usd'] ?? 0);
                    if ($price > 0) {
                        return $price;
                    }
                }
            } catch (Throwable $e) {
                Log::warning('CoinPay CoinGecko LTC rate fetch failed: '.$e->getMessage());
            }

            return (float) $this->manager->getSetting('networks.ltc.fallback_rate', 65.00);
        });
    }

    public function convertUsdToLtc(float $usdAmount): float
    {
        $rate = $this->getLtcRate();
        if ($rate <= 0) {
            $rate = 65.00;
        }

        return (float) number_format($usdAmount / $rate, 6, '.', '');
    }

    public function findIncomingTransaction(string $walletAddress, float $expectedAmount, Carbon $since, ?Carbon $until = null): ?array
    {
        $wallet = trim($walletAddress);

        $result = $this->findViaLitecoinSpace($wallet, $expectedAmount, $since, $until);
        if ($result !== null) {
            return $result;
        }

        return $this->findViaBlockchair($wallet, $expectedAmount, $since, $until);
    }

    protected function findViaLitecoinSpace(string $wallet, float $expectedAmount, Carbon $since, ?Carbon $until = null): ?array
    {
        try {
            $response = Http::timeout(6)->get("https://litecoinspace.org/api/address/{$wallet}/txs");
            if (! $response->successful()) {
                return null;
            }

            $txs = $response->json();
            if (empty($txs) || ! is_array($txs)) {
                return null;
            }

            $sinceTimestamp = $since->copy()->subSeconds(60)->timestamp;
            $untilTimestamp = $until?->timestamp;

            $hashes = array_map(
                fn ($tx): string => CoinPayManager::normalizeTxHash('ltc', (string) ($tx['txid'] ?? '')),
                $txs
            );
            $claimed = $this->manager->getClaimedHashLookup($hashes);

            foreach ($txs as $tx) {
                // Require 1+ block confirmation to prevent 0-conf RBF double-spend attacks
                if (($tx['status']['confirmed'] ?? false) !== true || empty($tx['status']['block_time'])) {
                    continue;
                }

                $txHash = CoinPayManager::normalizeTxHash('ltc', (string) ($tx['txid'] ?? ''));
                if ($txHash === '' || isset($claimed[$txHash])) {
                    continue;
                }

                $txTimestamp = (int) $tx['status']['block_time'];
                if ($txTimestamp < $sinceTimestamp || ($untilTimestamp !== null && $txTimestamp > $untilTimestamp)) {
                    continue;
                }

                $totalLitoshis = '0';
                foreach (($tx['vout'] ?? []) as $out) {
                    if (($out['scriptpubkey_address'] ?? '') === $wallet) {
                        $totalLitoshis = bcadd($totalLitoshis, (string) ($out['value'] ?? 0), 0);
                    }
                }

                $amount = (float) bcdiv($totalLitoshis, '100000000', 6);
                if ($amount > 0 && abs($amount - $expectedAmount) < 0.000002) {
                    $from = $tx['vin'][0]['prevout']['scriptpubkey_address'] ?? null;

                    return [
                        'tx_hash' => $txHash,
                        'amount' => $amount,
                        'from' => $from,
                        'timestamp' => $txTimestamp,
                    ];
                }
            }
        } catch (Throwable $e) {
            Log::warning('CoinPay LitecoinSpace check error: '.$e->getMessage());
        }

        return null;
    }

    protected function findViaBlockchair(string $wallet, float $expectedAmount, Carbon $since, ?Carbon $until = null): ?array
    {
        try {
            $response = Http::timeout(6)->get("https://api.blockchair.com/litecoin/dashboards/address/{$wallet}?transaction_details=true");
            if (! $response->successful()) {
                return null;
            }

            $data = $response->json()['data'][$wallet] ?? null;
            if (! is_array($data) || empty($data['transactions'])) {
                return null;
            }

            $txHashes = array_slice($data['transactions'], 0, 15);
            $normalizedHashes = array_map(
                fn ($h): string => CoinPayManager::normalizeTxHash('ltc', (string) $h),
                $txHashes
            );
            $claimed = $this->manager->getClaimedHashLookup($normalizedHashes);

            $sinceTimestamp = $since->copy()->subSeconds(60)->timestamp;
            $untilTimestamp = $until?->timestamp;

            foreach ($normalizedHashes as $txHash) {
                if ($txHash === '' || isset($claimed[$txHash])) {
                    continue;
                }

                $txRes = Http::timeout(5)->get("https://api.blockchair.com/litecoin/dashboards/transaction/{$txHash}");
                if (! $txRes->successful()) {
                    continue;
                }

                $txData = $txRes->json()['data'][$txHash] ?? null;
                if (! is_array($txData)) {
                    continue;
                }

                $blockId = (int) ($txData['transaction']['block_id'] ?? -1);
                if ($blockId <= 0) {
                    continue;
                }

                $txTimeStr = $txData['transaction']['time'] ?? null;
                $txTimestamp = $txTimeStr ? (int) strtotime((string) $txTimeStr) : 0;

                if ($txTimestamp < $sinceTimestamp || ($untilTimestamp !== null && $txTimestamp > $untilTimestamp)) {
                    continue;
                }

                $totalLitoshis = '0';
                foreach (($txData['outputs'] ?? []) as $out) {
                    if (($out['recipient'] ?? '') === $wallet) {
                        $totalLitoshis = bcadd($totalLitoshis, (string) ($out['value'] ?? 0), 0);
                    }
                }

                $amount = (float) bcdiv($totalLitoshis, '100000000', 6);
                if ($amount > 0 && abs($amount - $expectedAmount) < 0.000002) {
                    $from = $txData['inputs'][0]['recipient'] ?? null;

                    return [
                        'tx_hash' => $txHash,
                        'amount' => $amount,
                        'from' => $from,
                        'timestamp' => $txTimestamp,
                    ];
                }
            }
        } catch (Throwable $e) {
            Log::warning('CoinPay Blockchair LTC check error: '.$e->getMessage());
        }

        return null;
    }

    public function verifyTxHash(string $txHash, string $walletAddress, float $expectedAmount, bool $allowPartial = false): array
    {
        $cleanHash = CoinPayManager::normalizeTxHash('ltc', $txHash);
        $wallet = trim($walletAddress);

        if (strlen($cleanHash) !== 64 || ! ctype_xdigit($cleanHash)) {
            return ['success' => false, 'amount' => 0.0, 'message' => 'Invalid Litecoin transaction hash format.'];
        }

        try {
            $response = Http::timeout(6)->get("https://litecoinspace.org/api/tx/{$cleanHash}");
            if ($response->successful()) {
                $tx = $response->json();

                if (($tx['status']['confirmed'] ?? false) !== true) {
                    return [
                        'success' => false,
                        'amount' => 0.0,
                        'from' => null,
                        'message' => 'Transaction found in mempool (0 confirmations). Please wait for 1 block confirmation.',
                    ];
                }

                $totalLitoshis = '0';
                foreach (($tx['vout'] ?? []) as $out) {
                    if (($out['scriptpubkey_address'] ?? '') === $wallet) {
                        $totalLitoshis = bcadd($totalLitoshis, (string) ($out['value'] ?? 0), 0);
                    }
                }

                $amount = (float) bcdiv($totalLitoshis, '100000000', 6);
                if ($amount <= 0) {
                    return [
                        'success' => false,
                        'amount' => 0.0,
                        'from' => null,
                        'message' => "Transaction does not contain a positive output to wallet ({$wallet}).",
                    ];
                }

                if (! $allowPartial && $amount < ($expectedAmount - 0.00001)) {
                    return [
                        'success' => false,
                        'amount' => $amount,
                        'from' => null,
                        'message' => "Underpaid: Received {$amount} LTC, expected {$expectedAmount} LTC.",
                    ];
                }

                $from = $tx['vin'][0]['prevout']['scriptpubkey_address'] ?? null;

                return [
                    'success' => true,
                    'amount' => $amount,
                    'from' => $from,
                    'timestamp' => isset($tx['status']['block_time']) ? (int) $tx['status']['block_time'] : null,
                    'message' => "Confirmed on Litecoin network: received {$amount} LTC.",
                ];
            }
        } catch (Throwable $e) {
            Log::warning('CoinPay LitecoinSpace verifyTx error: '.$e->getMessage());
        }

        try {
            $response = Http::timeout(6)->get("https://api.blockchair.com/litecoin/dashboards/transaction/{$cleanHash}");
            if ($response->successful()) {
                $txData = $response->json()['data'][$cleanHash] ?? null;
                if (is_array($txData)) {
                    $blockId = (int) ($txData['transaction']['block_id'] ?? -1);
                    if ($blockId <= 0) {
                        return [
                            'success' => false,
                            'amount' => 0.0,
                            'from' => null,
                            'message' => 'Transaction is still unconfirmed in mempool. Please wait for 1 block confirmation.',
                        ];
                    }

                    $totalLitoshis = '0';
                    foreach (($txData['outputs'] ?? []) as $out) {
                        if (($out['recipient'] ?? '') === $wallet) {
                            $totalLitoshis = bcadd($totalLitoshis, (string) ($out['value'] ?? 0), 0);
                        }
                    }

                    $amount = (float) bcdiv($totalLitoshis, '100000000', 6);
                    if ($amount <= 0) {
                        return [
                            'success' => false,
                            'amount' => 0.0,
                            'from' => null,
                            'message' => "Transaction does not contain a positive output to wallet ({$wallet}).",
                        ];
                    }

                    if (! $allowPartial && $amount < ($expectedAmount - 0.00001)) {
                        return [
                            'success' => false,
                            'amount' => $amount,
                            'from' => null,
                            'message' => "Underpaid: Received {$amount} LTC, expected {$expectedAmount} LTC.",
                        ];
                    }

                    $from = $txData['inputs'][0]['recipient'] ?? null;
                    $txTimeStr = $txData['transaction']['time'] ?? null;

                    return [
                        'success' => true,
                        'amount' => $amount,
                        'from' => $from,
                        'timestamp' => $txTimeStr ? (int) strtotime((string) $txTimeStr) : null,
                        'message' => "Confirmed on Litecoin network: received {$amount} LTC.",
                    ];
                }
            }
        } catch (Throwable $e) {
            Log::warning('CoinPay Blockchair verifyTx error: '.$e->getMessage());
        }

        return [
            'success' => false,
            'amount' => 0.0,
            'from' => null,
            'message' => 'Transaction not found on Litecoin blockchain or could not be verified.',
        ];
    }
}
