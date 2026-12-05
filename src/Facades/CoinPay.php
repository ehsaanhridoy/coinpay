<?php

namespace EhsaanHridoy\CoinPay\Facades;

use Closure;
use EhsaanHridoy\CoinPay\CoinPayManager;
use EhsaanHridoy\CoinPay\Contracts\CryptoNetworkInterface;
use EhsaanHridoy\CoinPay\Models\CoinPayInvoice;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\Facade;

/**
 * @method static CoinPayManager resolveConfigUsing(Closure $resolver)
 * @method static CoinPayManager creditUsing(Closure $callback)
 * @method static mixed getSetting(string $key, mixed $default = null)
 * @method static class-string<CoinPayInvoice> invoiceModel()
 * @method static CoinPayManager registerNetwork(string $key, string $class)
 * @method static CryptoNetworkInterface network(string $key)
 * @method static array<string, array<string, mixed>> getAvailableNetworks()
 * @method static bool isEnabled()
 * @method static float calculateUniqueAmount(string $networkKey, float $baseAmount)
 * @method static CoinPayInvoice createInvoice(string $networkKey, float $baseAmount, ?Model $payable = null, array $metadata = [])
 * @method static array<string, mixed> checkInvoice(CoinPayInvoice $invoice)
 * @method static array<string, mixed> approveInvoice(CoinPayInvoice $invoice, string $txHash, float $receivedAmount, ?string $fromAddress = null, ?int $approvedBy = null)
 * @method static array<string, mixed> verifyTxHash(CoinPayInvoice $invoice, string $txHash, ?int $approvedBy = null, bool $allowPartial = true)
 *
 * @see CoinPayManager
 */
class CoinPay extends Facade
{
    protected static function getFacadeAccessor(): string
    {
        return CoinPayManager::class;
    }
}
