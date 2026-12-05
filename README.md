# CoinPay — Self-Hosted Non-Custodial Crypto Gateway for Laravel

[![Latest Version on Packagist](https://img.shields.io/packagist/v/ehsaanhridoy/coin-pay.svg?style=flat-square)](https://packagist.org/packages/ehsaanhridoy/coin-pay)
[![Total Downloads](https://img.shields.io/packagist/dt/ehsaanhridoy/coin-pay.svg?style=flat-square)](https://packagist.org/packages/ehsaanhridoy/coin-pay)
[![License](https://img.shields.io/packagist/l/ehsaanhridoy/coin-pay.svg?style=flat-square)](LICENSE)

**CoinPay** (`ehsaanhridoy/coin-pay`) is a **zero-fee, non-custodial, direct-to-wallet blockchain payment gateway** for Laravel 11, 12, and 13.

Accept **USDT (BEP-20)**, **USDT (TRC-20)**, and **Litecoin (LTC)** directly into your own cold/hot wallet addresses with **0% middleman commission**, **no KYC**, **no third-party gateway accounts**, and **no sweeping gas fees**.

---

## Key Features

- **100% Non-Custodial & Zero Sweeping Gas:** Funds land directly in your static wallet address (`0x...`, `T...`, `ltc1...`).
- **Collision-Free Micro-Offsets:** Automatically reserves unique decimal micro-offsets (e.g., `$10.14 USDT` or `0.153920 LTC`) under an atomic `Cache::lock` so concurrent invoices on a single wallet never collide.
- **Multi-Endpoint Failover Architecture:**
  - **BNB Smart Chain (`bep20`):** Direct JSON-RPC `eth_getLogs` chunked scanning across multiple public/custom BSC RPC nodes + **Etherscan V2 Unified API (`chainid=56`)** fallback.
  - **TRON (`trc20`):** **TronGrid** confirmed event/transfer verification + **TronScan** automatic fallback.
  - **Litecoin (`ltc`):** Live USD/LTC spot conversion (**Binance** + **CoinGecko** fallback) + **LitecoinSpace** & **Blockchair** UTXO verification.
- **Hardened Against Real-World Exploits:**
  - Blocks `0`-value token poisoning transfers (`$receivedAmount <= 0`).
  - Blocks `0`-confirmation Litecoin mempool RBF double-spends (requires `1+` block confirmation).
  - Requires `only_confirmed=true` on TRON transfers.
  - Case-normalized `tx_hash` uniqueness + `SELECT ... FOR UPDATE` row locking prevents replay & race-condition double-crediting.
- **Admin Underpaid / Partial Deposit Recovery:** Verify any customer `TxHash` against an invoice and credit the exact on-chain amount received (`allowPartial: true`).
- **Database Settings Friendly:** Override `.env` config dynamically at runtime using `CoinPay::resolveConfigUsing(...)`.

---

## Requirements

- **PHP:** `^8.2` with `ext-bcmath` enabled
- **Laravel:** `^11.0 | ^12.0 | ^13.0`

---

## Installation

Install the package via Composer:

```bash
composer require ehsaanhridoy/coin-pay
```

Publish the configuration file (optional) and run the database migration:

```bash
php artisan vendor:publish --tag="coin-pay-config"
php artisan migrate
```

*(If you wish to customize the migration before running it, publish it with `php artisan vendor:publish --tag="coin-pay-migrations"`.)*

---

## Configuration (`.env`)

Enable only the networks you want to accept and add your receiving wallet addresses:

```dotenv
COINPAY_ENABLED=true
COINPAY_REFERENCE_PREFIX=CP
COINPAY_EXPIRY_MINUTES=30

# BNB Smart Chain — USDT (BEP-20)
COINPAY_BEP20_ENABLED=true
COINPAY_BEP20_WALLET=0xYourBscWalletAddressHere
COINPAY_BEP20_RPC_URL=
COINPAY_ETHERSCAN_API_KEY=

# TRON — USDT (TRC-20)
COINPAY_TRC20_ENABLED=true
COINPAY_TRC20_WALLET=TYourTronWalletAddressHere
COINPAY_TRONGRID_API_KEY=

# Litecoin — Native LTC
COINPAY_LTC_ENABLED=true
COINPAY_LTC_WALLET=ltc1qYourLitecoinAddressHere
```

> **Tip:** `COINPAY_ETHERSCAN_API_KEY` and `COINPAY_TRONGRID_API_KEY` are optional (RPC and fallback explorers work out of the box), though adding free API keys increases rate limits under heavy traffic.

---

## Quick Start

### 1. Prepare Your `User` (or Wallet) Model

Add the `HasCoinPayInvoices` trait and implement `ReceivesCoinPayDeposits` on your `User` model to credit balances automatically inside CoinPay's atomic database transaction:

```php
<?php

namespace App\Models;

use EhsaanHridoy\CoinPay\Concerns\HasCoinPayInvoices;
use EhsaanHridoy\CoinPay\Contracts\ReceivesCoinPayDeposits;
use EhsaanHridoy\CoinPay\Models\CoinPayInvoice;
use Illuminate\Foundation\Auth\User as Authenticatable;

class User extends Authenticatable implements ReceivesCoinPayDeposits
{
    use HasCoinPayInvoices;

    public function creditCoinPayDeposit(float $creditedAmount, CoinPayInvoice $invoice): void
    {
        // Runs inside CoinPay's atomic DB::transaction() with row-level lock!
        $this->increment('balance', $creditedAmount);
    }
}
```

### 2. Create a Deposit Invoice

```php
use EhsaanHridoy\CoinPay\Facades\CoinPay;

// List all enabled & configured networks for your checkout UI
$networks = CoinPay::getAvailableNetworks();

// Create a $10.00 USD deposit invoice on BEP-20, TRC-20, or LTC
$invoice = $user->createCoinPayInvoice(
    networkKey: 'bep20', // 'bep20' | 'trc20' | 'ltc'
    baseAmount: 10.00,
    metadata: ['ip' => request()->ip()]
);

// Show these payment details + QR code to the customer:
$invoice->reference_id;    // e.g. "CP-BEP20-8F3K9A2B"
$invoice->wallet_address;  // Your static receiving wallet
$invoice->expected_amount; // Exact amount user MUST send (e.g. "10.140000" USDT or "0.148290" LTC)
$invoice->currency;        // "USDT" or "LTC"
$invoice->expires_at;      // Carbon timestamp
```

> **Important UX Note:** Always instruct customers to send the **exact `expected_amount`** (including decimals) after exchange withdrawal fees so automatic matching detects their transfer immediately.

### 3. Background Auto-Verification (Scheduler + Polling)

Register the built-in Artisan command in `routes/console.php` so pending invoices are verified every minute even if the customer closes their browser tab:

```php
use Illuminate\Support\Facades\Schedule;

Schedule::command('coin-pay:verify')
    ->everyMinute()
    ->withoutOverlapping();
```

You can also check a single invoice on-demand from a Livewire poll or AJAX endpoint:

```php
$result = CoinPay::checkInvoice($invoice);

// $result = [
//     'status' => 'pending' | 'approved' | 'expired',
//     'paid'   => true | false,
//     'message'=> '...',
// ]
```

---

## Alternative Ways to Credit Wallets

Besides implementing `ReceivesCoinPayDeposits` on your model, you can react to confirmed deposits via **Laravel Events** or a **Custom Callback**:

### Option A: Listen to `CoinPayDepositApproved`

Dispatched right after the approval transaction commits:

```php
use EhsaanHridoy\CoinPay\Events\CoinPayDepositApproved;
use Illuminate\Support\Facades\Event;

Event::listen(CoinPayDepositApproved::class, function (CoinPayDepositApproved $event) {
    $invoice = $event->invoice;
    $usdCredited = $event->creditedAmount;
    $txHash = $event->txHash;

    // Send Telegram/email notification, issue receipt, etc.
});
```

*(Other lifecycle events: `CoinPayInvoiceCreated` and `CoinPayInvoiceExpired`.)*

### Option B: Custom Callback in `AppServiceProvider`

```php
use EhsaanHridoy\CoinPay\Facades\CoinPay;
use EhsaanHridoy\CoinPay\Models\CoinPayInvoice;
use Illuminate\Database\Eloquent\Model;

public function boot(): void
{
    CoinPay::creditUsing(function (?Model $payable, float $creditedAmount, CoinPayInvoice $invoice): void {
        // Executed inside the atomic DB transaction
        WalletService::deposit($payable, $creditedAmount, $invoice->reference_id);
    });
}
```

---

## Admin Manual / Underpaid `TxHash` Verification

If a customer accidentally sends `$9.00 USDT` instead of `$10.14 USDT` (forgetting exchange withdrawal fees), auto-matching ignores it because the micro-offset does not match. An administrator can verify the customer's `TxHash` directly against the blockchain and credit the **exact on-chain received amount** (`$9.00`):

```php
$result = CoinPay::verifyTxHash(
    invoice: $invoice,
    txHash: $submittedTxHash,
    approvedBy: auth()->id(),
    allowPartial: true // Credits actual received on-chain amount!
);

if ($result['success']) {
    // Credited $result['amount'] USD and marked invoice approved!
}
```

---

## Dynamic Database Configuration (Admin Panel Settings)

If you store wallet addresses and API keys in a database `settings` table instead of `.env`, register a resolver in `AppServiceProvider::boot()`:

```php
use App\Models\Setting;
use EhsaanHridoy\CoinPay\Facades\CoinPay;

public function boot(): void
{
    CoinPay::resolveConfigUsing(fn (string $key, mixed $default) => match ($key) {
        'networks.bep20.enabled'        => (bool) Setting::get('bep20_enabled', $default),
        'networks.bep20.wallet_address' => Setting::get('bep20_wallet', $default),
        'networks.trc20.enabled'        => (bool) Setting::get('trc20_enabled', $default),
        'networks.trc20.wallet_address' => Setting::get('trc20_wallet', $default),
        'networks.ltc.enabled'          => (bool) Setting::get('ltc_enabled', $default),
        'networks.ltc.wallet_address'   => Setting::get('ltc_wallet', $default),
        default                         => $default,
    });
}
```

---

## Custom Blockchain Drivers

Need Polygon, Arbitrum, Solana, or Dogecoin? Implement `EhsaanHridoy\CoinPay\Contracts\CryptoNetworkInterface` and register your driver:

```php
CoinPay::registerNetwork('polygon', \App\Crypto\PolygonUsdtNetwork::class);
```

---

## Testing

```bash
composer install
vendor/bin/phpunit
```

---

## License

The MIT License (MIT). Please see [LICENSE](LICENSE) for more information.
