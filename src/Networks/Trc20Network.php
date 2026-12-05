<?php

namespace EhsaanHridoy\CoinPay\Networks;

use Carbon\Carbon;
use EhsaanHridoy\CoinPay\CoinPayManager;
use EhsaanHridoy\CoinPay\Contracts\CryptoNetworkInterface;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Throwable;

class Trc20Network implements CryptoNetworkInterface
{
    public const DEFAULT_CONTRACT = 'TR7NHqjeKQxGTCi8q8ZY4pL8otSzgjLj6t'; // Official TRON USDT

    public function __construct(
        protected CoinPayManager $manager,
    ) {}

    public function getNetworkKey(): string
    {
        return 'trc20';
    }

    public function getNetworkName(): string
    {
        return 'TRON (TRC-20)';
    }

    public function getCurrency(): string
    {
        return 'USDT';
    }

    public function isConfigured(): bool
    {
        return (bool) $this->manager->getSetting('networks.trc20.enabled', false)
            && ! empty($this->getWalletAddress());
    }

    public function getWalletAddress(): ?string
    {
        $addr = trim((string) $this->manager->getSetting('networks.trc20.wallet_address', ''));

        return $addr !== '' ? $addr : null;
    }

    public function getContractAddress(): string
    {
        $contract = trim((string) $this->manager->getSetting('networks.trc20.contract_address', ''));

        return $contract !== '' ? $contract : self::DEFAULT_CONTRACT;
    }

    public function getApiKey(): ?string
    {
        $key = trim((string) $this->manager->getSetting('networks.trc20.trongrid_api_key', ''));

        return $key !== '' ? $key : null;
    }

    public function getExplorerTxUrl(string $txHash): string
    {
        return "https://tronscan.org/#/transaction/{$txHash}";
    }

    public function getExplorerAddressUrl(string $walletAddress): string
    {
        return "https://tronscan.org/#/address/{$walletAddress}";
    }

    public function findIncomingTransaction(string $walletAddress, float $expectedAmount, Carbon $since, ?Carbon $until = null): ?array
    {
        $contract = $this->getContractAddress();
        $wallet = trim($walletAddress);
        $apiKey = $this->getApiKey();

        try {
            $url = "https://api.trongrid.io/v1/accounts/{$wallet}/transactions/trc20";
            $headers = ['Accept' => 'application/json'];
            if ($apiKey !== null) {
                $headers['TRON-PRO-API-KEY'] = $apiKey;
            }

            $response = Http::withHeaders($headers)
                ->timeout(10)
                ->get($url, [
                    'contract_address' => $contract,
                    'limit' => 40,
                    'only_to' => 'true',
                    'only_confirmed' => 'true',
                ]);

            if ($response->successful()) {
                $records = $response->json()['data'] ?? [];
                if (is_array($records) && $records !== []) {
                    $sinceTimestampMs = $since->copy()->subSeconds(45)->timestamp * 1000;
                    $untilTimestampMs = $until !== null ? $until->timestamp * 1000 : null;

                    $hashes = array_map(
                        fn ($tx): string => CoinPayManager::normalizeTxHash('trc20', (string) ($tx['transaction_id'] ?? '')),
                        $records
                    );
                    $claimed = $this->manager->getClaimedHashLookup($hashes);

                    foreach ($records as $tx) {
                        if (($tx['to'] ?? '') !== $wallet) {
                            continue;
                        }

                        $txTimestamp = (int) ($tx['block_timestamp'] ?? 0);
                        if ($txTimestamp < $sinceTimestampMs || ($untilTimestampMs !== null && $txTimestamp > $untilTimestampMs)) {
                            continue;
                        }

                        $txHash = CoinPayManager::normalizeTxHash('trc20', (string) ($tx['transaction_id'] ?? ''));
                        if ($txHash === '' || isset($claimed[$txHash])) {
                            continue;
                        }

                        $decimals = (int) ($tx['token_info']['decimals'] ?? 6);
                        $amount = (float) bcdiv((string) ($tx['value'] ?? '0'), bcpow('10', (string) $decimals, 0), 6);

                        if ($amount > 0 && abs($amount - $expectedAmount) < 0.000005) {
                            return [
                                'tx_hash' => $txHash,
                                'amount' => $amount,
                                'from' => (string) ($tx['from'] ?? ''),
                                'timestamp' => (int) ($txTimestamp / 1000),
                            ];
                        }
                    }
                }
            }

            return $this->findViaTronScan($wallet, $contract, $expectedAmount, $since, $until);
        } catch (Throwable $e) {
            Log::error('CoinPay TronGrid incoming check error: '.$e->getMessage());

            return $this->findViaTronScan($wallet, $contract, $expectedAmount, $since, $until);
        }
    }

    protected function findViaTronScan(string $wallet, string $contract, float $expectedAmount, Carbon $since, ?Carbon $until = null): ?array
    {
        try {
            $headers = [
                'User-Agent' => 'Mozilla/5.0 (compatible; CoinPay/1.0)',
                'Accept' => 'application/json',
            ];
            if ($apiKey = $this->getApiKey()) {
                $headers['TRON-PRO-API-KEY'] = $apiKey;
            }

            $response = Http::withHeaders($headers)->timeout(12)->get('https://apilist.tronscanapi.com/api/token_trc20/transfers', [
                'limit' => 40,
                'start' => 0,
                'contract_address' => $contract,
                'to_address' => $wallet,
                'confirm' => 'true',
            ]);

            if (! $response->successful()) {
                return null;
            }

            $records = $response->json()['token_transfers'] ?? [];
            if (! is_array($records) || $records === []) {
                return null;
            }

            $sinceTimestampMs = $since->copy()->subSeconds(45)->timestamp * 1000;
            $untilTimestampMs = $until !== null ? $until->timestamp * 1000 : null;

            $hashes = array_map(
                fn ($tx): string => CoinPayManager::normalizeTxHash('trc20', (string) ($tx['transaction_id'] ?? '')),
                $records
            );
            $claimed = $this->manager->getClaimedHashLookup($hashes);

            foreach ($records as $tx) {
                if (($tx['to_address'] ?? '') !== $wallet) {
                    continue;
                }
                if (isset($tx['confirmed']) && $tx['confirmed'] !== true) {
                    continue;
                }

                $txTimestamp = (int) ($tx['block_ts'] ?? 0);
                if ($txTimestamp < $sinceTimestampMs || ($untilTimestampMs !== null && $txTimestamp > $untilTimestampMs)) {
                    continue;
                }

                $txHash = CoinPayManager::normalizeTxHash('trc20', (string) ($tx['transaction_id'] ?? ''));
                if ($txHash === '' || isset($claimed[$txHash])) {
                    continue;
                }

                $decimals = (int) ($tx['decimals'] ?? 6);
                $amount = (float) bcdiv((string) ($tx['quant'] ?? '0'), bcpow('10', (string) $decimals, 0), 6);

                if ($amount > 0 && abs($amount - $expectedAmount) < 0.000005) {
                    return [
                        'tx_hash' => $txHash,
                        'amount' => $amount,
                        'from' => (string) ($tx['from_address'] ?? ''),
                        'timestamp' => (int) ($txTimestamp / 1000),
                    ];
                }
            }

            return null;
        } catch (Throwable $e) {
            Log::error('CoinPay TronScan fallback error: '.$e->getMessage());

            return null;
        }
    }

    public function verifyTxHash(string $txHash, string $walletAddress, float $expectedAmount, bool $allowPartial = false): array
    {
        $contract = $this->getContractAddress();
        $wallet = trim($walletAddress);
        $cleanHash = CoinPayManager::normalizeTxHash('trc20', $txHash);

        if (strlen($cleanHash) !== 64 || ! ctype_xdigit($cleanHash)) {
            return ['success' => false, 'amount' => 0.0, 'message' => 'Invalid TRON transaction hash format.'];
        }

        try {
            $gridResult = $this->verifyViaTronGrid($cleanHash, $wallet, $contract, $expectedAmount, $allowPartial);
            if ($gridResult !== null) {
                return $gridResult;
            }
        } catch (Throwable $e) {
            Log::warning("CoinPay TronGrid verifyTxHash error: {$e->getMessage()}, falling back to TronScan.");
        }

        return $this->verifyViaTronScan($cleanHash, $wallet, $contract, $expectedAmount, $allowPartial);
    }

    protected function verifyViaTronGrid(
        string $txHash,
        string $wallet,
        string $contract,
        float $expectedAmount,
        bool $allowPartial,
    ): ?array {
        $headers = ['Accept' => 'application/json'];
        if ($apiKey = $this->getApiKey()) {
            $headers['TRON-PRO-API-KEY'] = $apiKey;
        }

        $response = Http::withHeaders($headers)
            ->timeout(12)
            ->get("https://api.trongrid.io/v1/transactions/{$txHash}/events", [
                'only_confirmed' => 'true',
            ]);

        if (! $response->successful()) {
            return null;
        }

        $events = $response->json()['data'] ?? [];
        if (empty($events) || ! is_array($events)) {
            return null;
        }

        $totalAmount = 0.0;
        $fromBase58 = null;
        $timestamp = null;

        foreach ($events as $event) {
            if (($event['event_name'] ?? '') !== 'Transfer') {
                continue;
            }

            $contractAddress = (string) ($event['contract_address'] ?? ($event['caller_contract_address'] ?? ''));
            if (strcasecmp($contractAddress, $contract) !== 0) {
                continue;
            }

            $rawTo = (string) ($event['result']['to'] ?? ($event['result']['1'] ?? ''));
            $toBase58 = $this->hexToBase58($rawTo);

            if (strcasecmp($toBase58, $wallet) === 0 || strcasecmp($rawTo, $wallet) === 0) {
                $rawFrom = (string) ($event['result']['from'] ?? ($event['result']['0'] ?? ''));
                $fromBase58 = $this->hexToBase58($rawFrom) ?: $rawFrom;

                $rawVal = (string) ($event['result']['value'] ?? ($event['result']['2'] ?? '0'));
                $totalAmount += (float) bcdiv($rawVal, bcpow('10', '6', 0), 6);

                if (! empty($event['block_timestamp'])) {
                    $timestamp = (int) (((int) $event['block_timestamp']) / 1000);
                }
            }
        }

        if ($totalAmount <= 0) {
            return ['success' => false, 'amount' => 0.0, 'message' => 'No positive TRC-20 USDT transfer to designated wallet found in this transaction.'];
        }

        if (! $allowPartial && $totalAmount < ($expectedAmount - 0.000005)) {
            return ['success' => false, 'amount' => $totalAmount, 'message' => "Underpaid: Received {$totalAmount} USDT, expected {$expectedAmount} USDT."];
        }

        return [
            'success' => true,
            'amount' => round($totalAmount, 6),
            'from' => $fromBase58,
            'timestamp' => $timestamp,
            'message' => "Verified {$totalAmount} USDT on TRON network!",
        ];
    }

    protected function verifyViaTronScan(
        string $txHash,
        string $wallet,
        string $contract,
        float $expectedAmount,
        bool $allowPartial,
    ): array {
        try {
            $headers = [
                'User-Agent' => 'Mozilla/5.0 (compatible; CoinPay/1.0)',
                'Accept' => 'application/json',
            ];
            if ($apiKey = $this->getApiKey()) {
                $headers['TRON-PRO-API-KEY'] = $apiKey;
            }

            $response = Http::withHeaders($headers)
                ->timeout(15)
                ->get("https://apilist.tronscanapi.com/api/transaction-info?hash={$txHash}");

            if (! $response->successful()) {
                return ['success' => false, 'amount' => 0.0, 'message' => 'Unable to connect to TRON explorer.'];
            }

            $data = $response->json();
            if (empty($data['hash'])) {
                return ['success' => false, 'amount' => 0.0, 'message' => 'Transaction hash not found on TRON network.'];
            }

            if (($data['confirmed'] ?? false) !== true || ($data['contractRet'] ?? 'SUCCESS') !== 'SUCCESS') {
                return ['success' => false, 'amount' => 0.0, 'message' => 'Transaction is still awaiting solidity confirmation or failed on-chain.'];
            }

            $totalAmount = 0.0;
            $from = null;
            $timestamp = isset($data['timestamp']) ? (int) (((int) $data['timestamp']) / 1000) : null;

            $trc20Transfers = $data['trc20TransferInfo'] ?? ($data['transfersAllList'] ?? []);
            foreach ($trc20Transfers as $transfer) {
                if (($transfer['to_address'] ?? '') === $wallet && ($transfer['contract_address'] ?? '') === $contract) {
                    $decimals = (int) ($transfer['decimals'] ?? 6);
                    $rawVal = (string) ($transfer['amount_str'] ?? '0');
                    $totalAmount += (float) bcdiv($rawVal, bcpow('10', (string) $decimals, 0), 6);
                    $from = (string) ($transfer['from_address'] ?? '');
                }
            }

            if ($totalAmount <= 0) {
                return ['success' => false, 'amount' => 0.0, 'message' => 'Transaction did not transfer positive TRC-20 USDT to designated wallet.'];
            }

            if (! $allowPartial && $totalAmount < ($expectedAmount - 0.000005)) {
                return ['success' => false, 'amount' => $totalAmount, 'message' => "Underpaid: Received {$totalAmount} USDT, expected {$expectedAmount} USDT."];
            }

            return [
                'success' => true,
                'amount' => round($totalAmount, 6),
                'from' => $from,
                'timestamp' => $timestamp,
                'message' => "Verified {$totalAmount} USDT on TRON!",
            ];
        } catch (Throwable $e) {
            return ['success' => false, 'amount' => 0.0, 'message' => 'Verification failed: '.$e->getMessage()];
        }
    }

    /**
     * Convert TRON hex address (0x0a1b... or 410a1b...) to Base58Check address (T...).
     */
    public function hexToBase58(string $hex): string
    {
        $clean = trim($hex);
        if (str_starts_with(strtolower($clean), '0x')) {
            $clean = substr($clean, 2);
        }

        if (strlen($clean) === 40) {
            $clean = '41'.$clean;
        }

        if (strlen($clean) !== 42 || ! ctype_xdigit($clean)) {
            return '';
        }

        $bin = hex2bin($clean);
        if ($bin === false) {
            return '';
        }

        $hash0 = hash('sha256', $bin, true);
        $hash1 = hash('sha256', $hash0, true);
        $checksum = substr($hash1, 0, 4);
        $binWithChecksum = $bin.$checksum;

        $alphabet = '123456789ABCDEFGHJKLMNPQRSTUVWXYZabcdefghijkmnopqrstuvwxyz';
        $base = strlen($alphabet);

        $bytes = array_values(unpack('C*', $binWithChecksum));
        $digits = [0];

        foreach ($bytes as $byte) {
            $carry = $byte;
            $digitCount = count($digits);
            for ($j = 0; $j < $digitCount; $j++) {
                $carry += $digits[$j] << 8;
                $digits[$j] = $carry % $base;
                $carry = intdiv($carry, $base);
            }
            while ($carry > 0) {
                $digits[] = $carry % $base;
                $carry = intdiv($carry, $base);
            }
        }

        $result = '';
        foreach ($bytes as $byte) {
            if ($byte === 0) {
                $result .= $alphabet[0];
            } else {
                break;
            }
        }

        for ($i = count($digits) - 1; $i >= 0; $i--) {
            $result .= $alphabet[$digits[$i]];
        }

        return $result;
    }
}
