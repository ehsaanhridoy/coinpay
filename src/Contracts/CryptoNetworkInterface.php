<?php

namespace EhsaanHridoy\CoinPay\Contracts;

use Carbon\Carbon;

interface CryptoNetworkInterface
{
    public function getNetworkKey(): string;

    public function getNetworkName(): string;

    public function getCurrency(): string;

    public function isConfigured(): bool;

    public function getWalletAddress(): ?string;

    public function getContractAddress(): string;

    public function getExplorerTxUrl(string $txHash): string;

    public function getExplorerAddressUrl(string $walletAddress): string;

    /**
     * Search confirmed incoming transfers on blockchain for designated walletAddress and exact expectedAmount.
     *
     * @return array{tx_hash: string, amount: float, from: ?string, timestamp: int}|null
     */
    public function findIncomingTransaction(string $walletAddress, float $expectedAmount, Carbon $since, ?Carbon $until = null): ?array;

    /**
     * Verify a specific transaction hash on-chain (supports partial/underpaid amounts when $allowPartial is true).
     *
     * @return array{success: bool, amount: float, message: string, from: ?string, timestamp?: ?int}
     */
    public function verifyTxHash(string $txHash, string $walletAddress, float $expectedAmount, bool $allowPartial = false): array;
}
