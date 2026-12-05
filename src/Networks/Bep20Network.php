<?php

namespace EhsaanHridoy\CoinPay\Networks;

use Carbon\Carbon;
use EhsaanHridoy\CoinPay\CoinPayManager;
use EhsaanHridoy\CoinPay\Contracts\CryptoNetworkInterface;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Throwable;

class Bep20Network implements CryptoNetworkInterface
{
    public const DEFAULT_CONTRACT = '0x55d398326f99059fF775485246999027B3197955'; // Official BSC USDT

    // keccak256("Transfer(address,address,uint256)")
    public const TRANSFER_EVENT_TOPIC = '0xddf252ad1be2c89b69c2b068fc378daa952ba7f163c4a11628f55a4df523b3ef';

    // Etherscan V2 Unified API endpoint for BSC Mainnet (chainid=56)
    public const ETHERSCAN_V2_URL = 'https://api.etherscan.io/v2/api';

    public function __construct(
        protected CoinPayManager $manager,
    ) {}

    public function getNetworkKey(): string
    {
        return 'bep20';
    }

    public function getNetworkName(): string
    {
        return 'BNB Smart Chain (BEP-20)';
    }

    public function getCurrency(): string
    {
        return 'USDT';
    }

    public function isConfigured(): bool
    {
        return (bool) $this->manager->getSetting('networks.bep20.enabled', false)
            && ! empty($this->getWalletAddress());
    }

    public function getWalletAddress(): ?string
    {
        $addr = trim((string) $this->manager->getSetting('networks.bep20.wallet_address', ''));

        return $addr !== '' ? $addr : null;
    }

    public function getContractAddress(): string
    {
        $contract = trim((string) $this->manager->getSetting('networks.bep20.contract_address', ''));

        return $contract !== '' ? $contract : self::DEFAULT_CONTRACT;
    }

    public function getApiKey(): ?string
    {
        $key = trim((string) $this->manager->getSetting('networks.bep20.etherscan_api_key', ''));

        return $key !== '' ? $key : null;
    }

    public function getExplorerTxUrl(string $txHash): string
    {
        return "https://bscscan.com/tx/{$txHash}";
    }

    public function getExplorerAddressUrl(string $walletAddress): string
    {
        return "https://bscscan.com/address/{$walletAddress}";
    }

    /**
     * @return array<int, string>
     */
    public function getRpcEndpoints(): array
    {
        $defaults = (array) $this->manager->getSetting('networks.bep20.rpc_endpoints', [
            'https://bsc-rpc.publicnode.com',
            'https://bsc.publicnode.com',
            'https://bsc-dataseed.binance.org/',
            'https://bsc-dataseed1.defibit.io/',
            'https://bsc-dataseed2.defibit.io/',
        ]);

        $custom = trim((string) $this->manager->getSetting('networks.bep20.rpc_url', ''));
        if ($custom !== '') {
            return array_values(array_unique(array_merge([$custom], $defaults)));
        }

        return $defaults;
    }

    public static function stripHexPrefix(string $hex): string
    {
        $trimmed = trim($hex);

        return str_starts_with(strtolower($trimmed), '0x')
            ? substr($trimmed, 2)
            : $trimmed;
    }

    /**
     * @param  array<int, mixed>  $params
     */
    public function sendRpcRequest(string $method, array $params = []): mixed
    {
        foreach ($this->getRpcEndpoints() as $url) {
            try {
                $response = Http::timeout(4)
                    ->asJson()
                    ->post($url, [
                        'jsonrpc' => '2.0',
                        'method' => $method,
                        'params' => $params,
                        'id' => 1,
                    ]);

                if ($response->successful()) {
                    $json = $response->json();
                    if (is_array($json) && array_key_exists('result', $json) && $json['result'] !== null) {
                        return $json['result'];
                    }
                }
            } catch (Throwable) {
                continue;
            }
        }

        return null;
    }

    public function hexToDec(string $hex): string
    {
        $clean = strtolower(self::stripHexPrefix($hex));
        $clean = ltrim($clean, '0');

        if ($clean === '' || ! ctype_xdigit($clean)) {
            return '0';
        }

        $dec = '0';
        $len = strlen($clean);
        for ($i = 0; $i < $len; $i++) {
            $val = hexdec($clean[$i]);
            $dec = bcadd(bcmul($dec, '16', 0), (string) $val, 0);
        }

        return $dec;
    }

    public function padAddress(string $address): string
    {
        $clean = strtolower(self::stripHexPrefix($address));

        return '0x'.str_pad($clean, 64, '0', STR_PAD_LEFT);
    }

    public function findIncomingTransaction(string $walletAddress, float $expectedAmount, Carbon $since, ?Carbon $until = null): ?array
    {
        $rpcResult = $this->findViaRpc($walletAddress, $expectedAmount, $since, $until);
        if ($rpcResult !== null) {
            return $rpcResult;
        }

        return $this->findViaEtherscanV2($walletAddress, $expectedAmount, $since, $until);
    }

    public function findViaRpc(string $walletAddress, float $expectedAmount, Carbon $since, ?Carbon $until = null): ?array
    {
        try {
            $contract = strtolower($this->getContractAddress());
            $paddedWallet = $this->padAddress($walletAddress);

            $latestHex = $this->sendRpcRequest('eth_blockNumber');
            if (! is_string($latestHex) || $latestHex === '') {
                return null;
            }

            $latestBlock = (int) $this->hexToDec($latestHex);
            if ($latestBlock <= 0) {
                return null;
            }

            // Modern BSC block time is ~0.75s; scan up to 3,600 blocks (~45 minutes) in 900-block RPC chunks
            $invoiceAgeSec = abs($since->diffInSeconds(now()));
            $totalBlocksToScan = min(3600, max(60, (int) ceil(($invoiceAgeSec + 60) / 0.75)));
            $minTargetBlock = max(1, $latestBlock - $totalBlocksToScan);

            $earliestAllowedTimestamp = $since->copy()->subSeconds(45)->timestamp;
            $latestAllowedTimestamp = $until?->timestamp;

            $chunkSize = 900;
            $chunkEnd = $latestBlock;

            while ($chunkEnd >= $minTargetBlock) {
                $chunkStart = max($minTargetBlock, $chunkEnd - $chunkSize + 1);

                $logs = $this->sendRpcRequest('eth_getLogs', [[
                    'fromBlock' => '0x'.dechex($chunkStart),
                    'toBlock' => '0x'.dechex($chunkEnd),
                    'address' => $contract,
                    'topics' => [
                        self::TRANSFER_EVENT_TOPIC,
                        null,
                        $paddedWallet,
                    ],
                ]]);

                if (is_array($logs) && $logs !== []) {
                    $match = $this->matchRpcLogs($logs, $expectedAmount, $earliestAllowedTimestamp, $latestAllowedTimestamp);
                    if ($match !== null) {
                        return $match;
                    }
                }

                $chunkEnd = $chunkStart - 1;
            }

            return null;
        } catch (Throwable $e) {
            Log::error('CoinPay BSC RPC getLogs error: '.$e->getMessage());

            return null;
        }
    }

    /**
     * @param  array<int, mixed>  $logs
     * @return array{tx_hash: string, amount: float, from: string, timestamp: int}|null
     */
    protected function matchRpcLogs(
        array $logs,
        float $expectedAmount,
        int $earliestAllowedTimestamp,
        ?int $latestAllowedTimestamp,
    ): ?array {
        $reversedLogs = array_reverse($logs);

        $candidateHashes = [];
        foreach ($reversedLogs as $log) {
            if (is_array($log) && ! empty($log['transactionHash'])) {
                $candidateHashes[] = CoinPayManager::normalizeTxHash('bep20', (string) $log['transactionHash']);
            }
        }

        $claimedHashes = $this->manager->getClaimedHashLookup($candidateHashes);

        foreach ($reversedLogs as $log) {
            if (! is_array($log) || ($log['removed'] ?? false) === true) {
                continue;
            }

            $txHash = CoinPayManager::normalizeTxHash('bep20', (string) ($log['transactionHash'] ?? ''));
            if ($txHash === '' || isset($claimedHashes[strtolower($txHash)])) {
                continue;
            }

            $decVal = $this->hexToDec((string) ($log['data'] ?? '0x0'));
            $amount = (float) bcdiv($decVal, bcpow('10', '18', 0), 6);

            if ($amount <= 0) {
                continue;
            }

            if (abs($amount - $expectedAmount) < 0.000005) {
                $blockHex = $log['blockNumber'] ?? null;
                if (! is_string($blockHex) || $blockHex === '') {
                    continue;
                }

                $blockData = $this->sendRpcRequest('eth_getBlockByNumber', [$blockHex, false]);
                if (! is_array($blockData) || empty($blockData['timestamp'])) {
                    continue;
                }

                $blockTimestamp = (int) $this->hexToDec((string) $blockData['timestamp']);
                if ($blockTimestamp < $earliestAllowedTimestamp) {
                    continue;
                }
                if ($latestAllowedTimestamp !== null && $blockTimestamp > $latestAllowedTimestamp) {
                    continue;
                }

                $fromTopic = (string) ($log['topics'][1] ?? '');
                $fromAddress = strlen($fromTopic) >= 40 ? '0x'.strtolower(substr($fromTopic, -40)) : '';

                return [
                    'tx_hash' => $txHash,
                    'amount' => $amount,
                    'from' => $fromAddress,
                    'timestamp' => $blockTimestamp,
                ];
            }
        }

        return null;
    }

    public function findViaEtherscanV2(string $walletAddress, float $expectedAmount, Carbon $since, ?Carbon $until = null): ?array
    {
        $apiKey = $this->getApiKey();
        if ($apiKey === null) {
            return null;
        }

        $contract = strtolower($this->getContractAddress());
        $wallet = strtolower(trim($walletAddress));

        try {
            $response = Http::timeout(8)->get(self::ETHERSCAN_V2_URL, [
                'chainid' => 56,
                'module' => 'account',
                'action' => 'tokentx',
                'contractaddress' => $contract,
                'address' => $wallet,
                'page' => 1,
                'offset' => 40,
                'sort' => 'desc',
                'apikey' => $apiKey,
            ]);

            if (! $response->successful()) {
                return null;
            }

            $data = $response->json();
            if (($data['status'] ?? '0') !== '1' || empty($data['result']) || ! is_array($data['result'])) {
                return null;
            }

            $sinceTimestamp = $since->copy()->subSeconds(45)->timestamp;
            $untilTimestamp = $until?->timestamp;

            $hashes = array_map(
                fn ($tx): string => CoinPayManager::normalizeTxHash('bep20', (string) ($tx['hash'] ?? '')),
                $data['result']
            );
            $claimed = $this->manager->getClaimedHashLookup($hashes);

            foreach ($data['result'] as $tx) {
                if (strtolower((string) ($tx['to'] ?? '')) !== $wallet || strtolower((string) ($tx['contractAddress'] ?? '')) !== $contract) {
                    continue;
                }

                $txTimestamp = (int) ($tx['timeStamp'] ?? 0);
                if ($txTimestamp < $sinceTimestamp || ($untilTimestamp !== null && $txTimestamp > $untilTimestamp)) {
                    continue;
                }

                $txHash = CoinPayManager::normalizeTxHash('bep20', (string) ($tx['hash'] ?? ''));
                if ($txHash === '' || isset($claimed[strtolower($txHash)])) {
                    continue;
                }

                $decimals = (int) ($tx['tokenDecimal'] ?? 18);
                $amount = (float) bcdiv((string) ($tx['value'] ?? '0'), bcpow('10', (string) $decimals, 0), 6);

                if ($amount > 0 && abs($amount - $expectedAmount) < 0.000005) {
                    return [
                        'tx_hash' => $txHash,
                        'amount' => $amount,
                        'from' => strtolower((string) ($tx['from'] ?? '')),
                        'timestamp' => $txTimestamp,
                    ];
                }
            }

            return null;
        } catch (Throwable $e) {
            Log::error('CoinPay Etherscan V2 fallback error: '.$e->getMessage());

            return null;
        }
    }

    public function verifyTxHash(string $txHash, string $walletAddress, float $expectedAmount, bool $allowPartial = false): array
    {
        $cleanHash = CoinPayManager::normalizeTxHash('bep20', $txHash);
        $contract = strtolower($this->getContractAddress());
        $wallet = strtolower(trim($walletAddress));

        if (strlen(self::stripHexPrefix($cleanHash)) !== 64 || ! ctype_xdigit(self::stripHexPrefix($cleanHash))) {
            return ['success' => false, 'amount' => 0.0, 'message' => 'Invalid BEP-20 transaction hash format.'];
        }

        try {
            $receipt = $this->sendRpcRequest('eth_getTransactionReceipt', [$cleanHash]);

            if (is_array($receipt) && $receipt !== []) {
                $status = (int) $this->hexToDec((string) ($receipt['status'] ?? '0x0'));
                if ($status !== 1) {
                    return ['success' => false, 'amount' => 0.0, 'message' => 'Transaction failed/reverted on BNB Smart Chain.'];
                }

                $totalAmount = 0.0;
                $senderAddress = null;

                foreach (($receipt['logs'] ?? []) as $log) {
                    if (! is_array($log) || ($log['removed'] ?? false) === true) {
                        continue;
                    }
                    if (strtolower((string) ($log['address'] ?? '')) !== $contract) {
                        continue;
                    }

                    $topics = $log['topics'] ?? [];
                    if (empty($topics) || strcasecmp((string) $topics[0], self::TRANSFER_EVENT_TOPIC) !== 0) {
                        continue;
                    }

                    $toTopic = strtolower((string) ($topics[2] ?? ''));
                    $toAddr = strlen($toTopic) >= 40 ? '0x'.substr($toTopic, -40) : '';

                    if (strcasecmp($toAddr, $wallet) === 0) {
                        $decVal = $this->hexToDec((string) ($log['data'] ?? '0x0'));
                        $totalAmount += (float) bcdiv($decVal, bcpow('10', '18', 0), 6);
                        $fromTopic = strtolower((string) ($topics[1] ?? ''));
                        $senderAddress = strlen($fromTopic) >= 40 ? '0x'.substr($fromTopic, -40) : null;
                    }
                }

                if ($totalAmount <= 0) {
                    return [
                        'success' => false,
                        'amount' => 0.0,
                        'message' => 'No positive BEP-20 USDT transfer to designated wallet found in this transaction.',
                    ];
                }

                if (! $allowPartial && $totalAmount < ($expectedAmount - 0.000005)) {
                    return [
                        'success' => false,
                        'amount' => $totalAmount,
                        'message' => "Underpaid: Received {$totalAmount} USDT, expected {$expectedAmount} USDT.",
                    ];
                }

                $blockTimestamp = null;
                if (! empty($receipt['blockNumber'])) {
                    $blockData = $this->sendRpcRequest('eth_getBlockByNumber', [(string) $receipt['blockNumber'], false]);
                    if (is_array($blockData) && ! empty($blockData['timestamp'])) {
                        $blockTimestamp = (int) $this->hexToDec((string) $blockData['timestamp']);
                    }
                }

                return [
                    'success' => true,
                    'amount' => round($totalAmount, 6),
                    'from' => $senderAddress,
                    'timestamp' => $blockTimestamp,
                    'message' => "Verified {$totalAmount} USDT on BNB Smart Chain!",
                ];
            }
        } catch (Throwable $e) {
            Log::warning('CoinPay RPC verifyTxHash failed: '.$e->getMessage());
        }

        return $this->verifyViaEtherscanV2($cleanHash, $wallet, $contract, $expectedAmount, $allowPartial);
    }

    protected function verifyViaEtherscanV2(
        string $cleanHash,
        string $wallet,
        string $contract,
        float $expectedAmount,
        bool $allowPartial,
    ): array {
        $apiKey = $this->getApiKey();
        if ($apiKey === null) {
            return [
                'success' => false,
                'amount' => 0.0,
                'message' => 'Transaction not found on BSC RPC nodes yet. Please wait for block confirmation.',
            ];
        }

        try {
            $response = Http::timeout(10)->get(self::ETHERSCAN_V2_URL, [
                'chainid' => 56,
                'module' => 'account',
                'action' => 'tokentx',
                'contractaddress' => $contract,
                'address' => $wallet,
                'page' => 1,
                'offset' => 100,
                'sort' => 'desc',
                'apikey' => $apiKey,
            ]);

            if (! $response->successful()) {
                return ['success' => false, 'amount' => 0.0, 'message' => 'Unable to reach BSC explorer API.'];
            }

            $records = $response->json()['result'] ?? [];
            if (! is_array($records)) {
                return ['success' => false, 'amount' => 0.0, 'message' => 'No matching token transfers found.'];
            }

            $totalAmount = 0.0;
            $from = null;
            $timestamp = null;

            foreach ($records as $tx) {
                if (strcasecmp((string) ($tx['hash'] ?? ''), $cleanHash) === 0) {
                    if (strtolower((string) ($tx['to'] ?? '')) !== $wallet || strtolower((string) ($tx['contractAddress'] ?? '')) !== $contract) {
                        continue;
                    }

                    $decimals = (int) ($tx['tokenDecimal'] ?? 18);
                    $totalAmount += (float) bcdiv((string) ($tx['value'] ?? '0'), bcpow('10', (string) $decimals, 0), 6);
                    $from = strtolower((string) ($tx['from'] ?? ''));
                    $timestamp = (int) ($tx['timeStamp'] ?? 0);
                }
            }

            if ($totalAmount <= 0) {
                return ['success' => false, 'amount' => 0.0, 'message' => 'Transaction hash not found in transfers to designated BSC wallet.'];
            }

            if (! $allowPartial && $totalAmount < ($expectedAmount - 0.000005)) {
                return ['success' => false, 'amount' => $totalAmount, 'message' => "Underpaid: Received {$totalAmount} USDT, expected {$expectedAmount} USDT."];
            }

            return [
                'success' => true,
                'amount' => round($totalAmount, 6),
                'from' => $from,
                'timestamp' => $timestamp,
                'message' => "Verified {$totalAmount} USDT on BSC!",
            ];
        } catch (Throwable $e) {
            return ['success' => false, 'amount' => 0.0, 'message' => 'Verification failed: '.$e->getMessage()];
        }
    }
}
