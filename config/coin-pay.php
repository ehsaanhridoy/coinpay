<?php

use EhsaanHridoy\CoinPay\Models\CoinPayInvoice;
use EhsaanHridoy\CoinPay\Networks\Bep20Network;
use EhsaanHridoy\CoinPay\Networks\LtcNetwork;
use EhsaanHridoy\CoinPay\Networks\Trc20Network;

return [

    /*
    |--------------------------------------------------------------------------
    | Enable Direct Crypto Payments
    |--------------------------------------------------------------------------
    |
    | Master switch to enable or disable CoinPay invoice generation globally.
    |
    */
    'enabled' => env('COINPAY_ENABLED', true),

    /*
    |--------------------------------------------------------------------------
    | Database & Eloquent Model Configuration
    |--------------------------------------------------------------------------
    |
    | Customize the table name, invoice model class, auto-migration loading,
    | and invoice reference prefix (e.g., CP-BEP20-XXXXXXXX).
    |
    */
    'table_name' => env('COINPAY_TABLE', 'coin_pay_invoices'),

    'invoice_model' => CoinPayInvoice::class,

    'load_migrations' => true,

    'reference_prefix' => env('COINPAY_REFERENCE_PREFIX', 'CP'),

    /*
    |--------------------------------------------------------------------------
    | Timing & Reservation Windows
    |--------------------------------------------------------------------------
    |
    | - default_expiry_minutes: How long a user has to send funds.
    | - grace_period_minutes: Extra window after expiry to catch in-flight txs.
    | - offset_reservation_minutes: Cooldown before reusing a micro-offset.
    | - manual_verify_max_age_days: Reject ancient historical hashes older than N days.
    |
    */
    'default_expiry_minutes' => (int) env('COINPAY_EXPIRY_MINUTES', 30),

    'grace_period_minutes' => (int) env('COINPAY_GRACE_MINUTES', 3),

    'offset_reservation_minutes' => (int) env('COINPAY_OFFSET_RESERVATION_MINUTES', 120),

    'manual_verify_max_age_days' => (int) env('COINPAY_MANUAL_MAX_AGE_DAYS', 7),

    /*
    |--------------------------------------------------------------------------
    | Registered Blockchain Network Drivers
    |--------------------------------------------------------------------------
    |
    | Map network keys to driver classes implementing CryptoNetworkInterface.
    | You may add custom EVM / UTXO drivers here or via CoinPay::registerNetwork().
    |
    */
    'drivers' => [
        'bep20' => Bep20Network::class,
        'trc20' => Trc20Network::class,
        'ltc' => LtcNetwork::class,
    ],

    /*
    |--------------------------------------------------------------------------
    | Network Credentials & Wallet Addresses
    |--------------------------------------------------------------------------
    */
    'networks' => [

        'bep20' => [
            'enabled' => (bool) env('COINPAY_BEP20_ENABLED', false),
            'wallet_address' => env('COINPAY_BEP20_WALLET', ''),
            'contract_address' => env('COINPAY_BEP20_CONTRACT', '0x55d398326f99059fF775485246999027B3197955'),
            'rpc_url' => env('COINPAY_BEP20_RPC_URL', ''),
            'etherscan_api_key' => env('COINPAY_ETHERSCAN_API_KEY', ''),
            'expiry_minutes' => (int) env('COINPAY_BEP20_EXPIRY_MINUTES', 30),
            'rpc_endpoints' => [
                'https://bsc-rpc.publicnode.com',
                'https://bsc.publicnode.com',
                'https://bsc-dataseed.binance.org/',
                'https://bsc-dataseed1.defibit.io/',
                'https://bsc-dataseed2.defibit.io/',
            ],
        ],

        'trc20' => [
            'enabled' => (bool) env('COINPAY_TRC20_ENABLED', false),
            'wallet_address' => env('COINPAY_TRC20_WALLET', ''),
            'contract_address' => env('COINPAY_TRC20_CONTRACT', 'TR7NHqjeKQxGTCi8q8ZY4pL8otSzgjLj6t'),
            'trongrid_api_key' => env('COINPAY_TRONGRID_API_KEY', ''),
            'expiry_minutes' => (int) env('COINPAY_TRC20_EXPIRY_MINUTES', 30),
        ],

        'ltc' => [
            'enabled' => (bool) env('COINPAY_LTC_ENABLED', false),
            'wallet_address' => env('COINPAY_LTC_WALLET', ''),
            'fallback_rate' => (float) env('COINPAY_LTC_FALLBACK_RATE', 65.00),
            'rate_cache_seconds' => (int) env('COINPAY_LTC_RATE_CACHE_SECONDS', 45),
            'expiry_minutes' => (int) env('COINPAY_LTC_EXPIRY_MINUTES', 30),
        ],

    ],

];
