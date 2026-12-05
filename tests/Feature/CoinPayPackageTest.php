<?php

namespace EhsaanHridoy\CoinPay\Tests\Feature;

use EhsaanHridoy\CoinPay\Concerns\HasCoinPayInvoices;
use EhsaanHridoy\CoinPay\Contracts\ReceivesCoinPayDeposits;
use EhsaanHridoy\CoinPay\Events\CoinPayDepositApproved;
use EhsaanHridoy\CoinPay\Events\CoinPayInvoiceCreated;
use EhsaanHridoy\CoinPay\Facades\CoinPay;
use EhsaanHridoy\CoinPay\Models\CoinPayInvoice;
use EhsaanHridoy\CoinPay\Networks\Trc20Network;
use EhsaanHridoy\CoinPay\Tests\TestCase;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Http;

class FakePayableUser extends Model implements ReceivesCoinPayDeposits
{
    use HasCoinPayInvoices;

    protected $table = 'test_users';

    protected $guarded = ['id'];

    public function creditCoinPayDeposit(float $creditedAmount, CoinPayInvoice $invoice): void
    {
        $this->increment('balance', $creditedAmount);
    }
}

class CoinPayPackageTest extends TestCase
{
    public function test_it_generates_collision_free_micro_offset_invoices_and_dispatches_created_event(): void
    {
        Event::fake([CoinPayInvoiceCreated::class]);

        $user = FakePayableUser::query()->create(['email' => 'alice@example.com']);

        $first = $user->createCoinPayInvoice('bep20', 10.00, ['order_id' => 101]);
        $second = $user->createCoinPayInvoice('bep20', 10.00, ['order_id' => 102]);

        $this->assertTrue($first->isPending());
        $this->assertStringStartsWith('CP-BEP20-', $first->reference_id);
        $this->assertGreaterThan(10.00, (float) $first->expected_amount);
        $this->assertLessThanOrEqual(11.99, (float) $first->expected_amount);
        $this->assertNotEquals((float) $first->expected_amount, (float) $second->expected_amount);

        Event::assertDispatchedTimes(CoinPayInvoiceCreated::class, 2);
    }

    public function test_it_credits_payable_via_contract_and_dispatches_deposit_approved_event(): void
    {
        Event::fake([CoinPayDepositApproved::class]);

        $user = FakePayableUser::query()->create(['email' => 'bob@example.com', 'balance' => 0]);
        $invoice = $user->createCoinPayInvoice('bep20', 5.00);

        $txHash = '0x'.str_repeat('a', 64);
        $res = CoinPay::approveInvoice($invoice, $txHash, (float) $invoice->expected_amount, '0x2222222222222222222222222222222222222222');

        $this->assertTrue($res['paid']);
        $this->assertSame('approved', $res['status']);
        $this->assertEqualsWithDelta((float) $invoice->expected_amount, (float) $user->fresh()->balance, 0.0001);

        Event::assertDispatched(CoinPayDepositApproved::class, function (CoinPayDepositApproved $event) use ($invoice, $txHash): bool {
            return $event->invoice->is($invoice) && $event->txHash === $txHash;
        });
    }

    public function test_it_supports_custom_credit_callback_and_dynamic_config_resolver(): void
    {
        CoinPay::resolveConfigUsing(function (string $key, mixed $default): mixed {
            if ($key === 'reference_prefix') {
                return 'CUSTOM';
            }

            return $default;
        });

        $callbackCalled = false;
        CoinPay::creditUsing(function (?Model $payable, float $creditedAmount, CoinPayInvoice $invoice) use (&$callbackCalled): void {
            $callbackCalled = $creditedAmount > 0 && $invoice->isApproved();
        });

        $invoice = CoinPay::createInvoice('trc20', 15.00);
        $this->assertStringStartsWith('CUSTOM-TRC20-', $invoice->reference_id);

        CoinPay::approveInvoice($invoice, str_repeat('b', 64), (float) $invoice->expected_amount);
        $this->assertTrue($callbackCalled);
    }

    public function test_it_rejects_zero_value_transfers_and_case_insensitive_duplicate_tx_hashes(): void
    {
        $first = CoinPay::createInvoice('bep20', 5.00);
        $second = CoinPay::createInvoice('bep20', 5.00);

        $zeroAttempt = CoinPay::approveInvoice($first, '0x'.str_repeat('c', 64), 0.0);
        $this->assertFalse($zeroAttempt['paid']);
        $this->assertSame('failed', $zeroAttempt['status']);

        $validHashLower = '0x'.str_repeat('ab', 32);
        $validHashUpper = '0x'.str_repeat('AB', 32);

        $approved = CoinPay::approveInvoice($first, $validHashLower, 5.12);
        $this->assertTrue($approved['paid']);

        $replayAttempt = CoinPay::approveInvoice($second, $validHashUpper, 5.12);
        $this->assertFalse($replayAttempt['paid']);
        $this->assertSame('failed', $replayAttempt['status']);
    }

    public function test_it_verifies_underpaid_bep20_tx_hash_via_rpc_when_partial_allowed(): void
    {
        $user = FakePayableUser::query()->create(['email' => 'underpaid@example.com', 'balance' => 0]);
        $invoice = $user->createCoinPayInvoice('bep20', 10.00);
        $txHash = '0x'.str_repeat('d', 64);

        // Simulate 5.16 USDT (5.16 * 10^18 = 5160000000000000000 = 0x479b980d9f640000)
        $amountHex = '0x'.str_pad('479b980d9f640000', 64, '0', STR_PAD_LEFT);
        $paddedWallet = '0x'.str_pad('1111111111111111111111111111111111111111', 64, '0', STR_PAD_LEFT);
        $paddedSender = '0x'.str_pad('3333333333333333333333333333333333333333', 64, '0', STR_PAD_LEFT);

        Http::fake([
            'https://rpc.example.test' => function ($request) use ($amountHex, $paddedWallet, $paddedSender) {
                $method = $request['method'] ?? '';

                if ($method === 'eth_getTransactionReceipt') {
                    return Http::response([
                        'jsonrpc' => '2.0',
                        'id' => 1,
                        'result' => [
                            'status' => '0x1',
                            'blockNumber' => '0x100',
                            'logs' => [[
                                'removed' => false,
                                'address' => '0x55d398326f99059fF775485246999027B3197955',
                                'topics' => [
                                    '0xddf252ad1be2c89b69c2b068fc378daa952ba7f163c4a11628f55a4df523b3ef',
                                    $paddedSender,
                                    $paddedWallet,
                                ],
                                'data' => $amountHex,
                            ]],
                        ],
                    ]);
                }

                return Http::response([
                    'jsonrpc' => '2.0',
                    'id' => 1,
                    'result' => [
                        'timestamp' => '0x'.dechex(now()->timestamp),
                    ],
                ]);
            },
        ]);

        $strictCheck = CoinPay::verifyTxHash($invoice, $txHash, approvedBy: null, allowPartial: false);
        $this->assertFalse($strictCheck['success']);

        $adminPartial = CoinPay::verifyTxHash($invoice, $txHash, approvedBy: 1, allowPartial: true);
        $this->assertTrue($adminPartial['success']);
        $this->assertEqualsWithDelta(5.16, (float) $user->fresh()->balance, 0.0001);
        $this->assertSame(1, (int) $invoice->fresh()->approved_by);
    }

    public function test_it_converts_tron_hex_addresses_with_leading_zero_nibble_correctly(): void
    {
        /** @var Trc20Network $trc20 */
        $trc20 = CoinPay::network('trc20');

        // 0x0000000000000000000000000000000000000000 -> 41 + 40 zeros -> T9yD14Nj9j7xAB4dbGeiX9h8unkKHxuWwb
        $converted = $trc20->hexToBase58('0x0000000000000000000000000000000000000000');

        $this->assertSame('T9yD14Nj9j7xAB4dbGeiX9h8unkKHxuWwb', $converted);
    }

    public function test_it_rejects_unconfirmed_mempool_litecoin_transactions(): void
    {
        Http::fake([
            'https://api.binance.com/*' => Http::response(['price' => '100.00']),
            'https://litecoinspace.org/api/tx/*' => Http::response([
                'txid' => str_repeat('e', 64),
                'status' => ['confirmed' => false],
                'vout' => [[
                    'scriptpubkey_address' => 'ltc1qxy2kgdygjrsqtzq2n0yrf2493p83kkfjhx0wlh',
                    'value' => 10050000,
                ]],
            ]),
        ]);

        $invoice = CoinPay::createInvoice('ltc', 10.00);
        $res = CoinPay::verifyTxHash($invoice, str_repeat('e', 64), approvedBy: 1, allowPartial: true);

        $this->assertFalse($res['success']);
        $this->assertStringContainsString('0 confirmations', $res['message']);
    }

    public function test_verify_artisan_command_approves_confirmed_pending_invoices(): void
    {
        $user = FakePayableUser::query()->create(['email' => 'cron@example.com', 'balance' => 0]);
        $invoice = $user->createCoinPayInvoice('trc20', 5.00);
        $expectedRaw = (string) (int) round(((float) $invoice->expected_amount) * 1_000_000);

        Http::fake([
            'https://api.trongrid.io/*' => Http::response([
                'data' => [[
                    'transaction_id' => str_repeat('f', 64),
                    'from' => 'TMuA6YqfCeX8EhbfYEg5y7S4DqzSJireY9',
                    'to' => 'T9yD14Nj9j7xAB4dbGeiX9h8unkKHxuWwb',
                    'block_timestamp' => now()->timestamp * 1000,
                    'value' => $expectedRaw,
                    'token_info' => ['decimals' => 6],
                ]],
            ]),
        ]);

        $this->artisan('coin-pay:verify')
            ->assertSuccessful();

        $this->assertTrue($invoice->fresh()->isApproved());
        $this->assertEqualsWithDelta((float) $invoice->expected_amount, (float) $user->fresh()->balance, 0.0001);
    }
}
