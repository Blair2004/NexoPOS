<?php

namespace Tests\Feature;

use App\Models\AccountingJournal;
use App\Models\Customer;
use App\Models\CustomerAccountHistory;
use App\Models\CustomerGroup;
use App\Models\Order;
use App\Models\OrderInstalment;
use App\Models\OrderPayment;
use App\Models\Role;
use App\Models\Unit;
use App\Models\UnitGroup;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

class AccountPaymentIntegrityTest extends TestCase
{
    use DatabaseTransactions;

    public function test_order_payment_routes_reject_negative_values_without_wallet_or_order_changes(): void
    {
        $admin = Role::namespace( Role::ADMIN )->users()->firstOrFail();
        Sanctum::actingAs( $admin, [ '*' ] );
        $group = new CustomerGroup;
        $group->name = 'Payment regression customer group';
        $group->author_id = $admin->id;
        $group->save();
        $customer = Customer::factory()->create( [ 'group_id' => $group->id ] );
        $unitGroup = UnitGroup::factory()->create();
        $unit = Unit::factory()->create( [ 'group_id' => $unitGroup->id, 'identifier' => 'account-test-unit' ] );

        $walletUrl = '/api/customers/' . $customer->id . '/account-history';
        $this->postJson( $walletUrl, [
            'operation' => CustomerAccountHistory::OPERATION_ADD,
            'amount' => 100,
        ] )->assertOk();
        $baseline = $this->snapshot( $customer );

        $payment = [ 'identifier' => OrderPayment::PAYMENT_ACCOUNT, 'value' => -25 ];
        $payload = [
            'customer_id' => $customer->id,
            'type' => [ 'identifier' => 'takeaway' ],
            'payment_status' => Order::PAYMENT_UNPAID,
            'shipping' => 0,
            'products' => [[ 'name' => 'Regression item', 'quantity' => 1, 'unit_price' => 80, 'unit_id' => $unit->id ]],
            'payments' => [$payment, ['identifier' => OrderPayment::PAYMENT_CASH, 'value' => 40]],
        ];

        $this->postJson( '/api/orders', $payload )->assertForbidden();
        $this->assertSame( $baseline, $this->snapshot( $customer ) );

        $payload['payments'] = [];
        $orderId = $this->postJson( '/api/orders', $payload )->assertOk()->json( 'data.order.id' );
        $order = Order::findOrFail( $orderId );
        $before = $this->snapshot( $customer );

        $payload['payments'] = [$payment];
        $this->putJson( '/api/orders/' . $orderId, $payload )->assertForbidden();
        $this->postJson( '/api/orders/' . $orderId . '/payments', $payment )->assertUnprocessable();
        $this->assertSame( $before, $this->snapshot( $customer ) );

        $instalment = new OrderInstalment;
        $instalment->order_id = $orderId;
        $instalment->amount = -25;
        $instalment->date = now()->toDateTimeString();
        $instalment->save();

        $this->postJson( '/api/orders/' . $orderId . '/instalments/' . $instalment->id . '/pay', [
            'payment_type' => OrderPayment::PAYMENT_ACCOUNT,
        ] )->assertForbidden();
        $this->assertFalse( (bool) $instalment->fresh()->paid );
        $this->assertSame( $before, $this->snapshot( $customer ) );

        $this->postJson( $walletUrl, [
            'operation' => CustomerAccountHistory::OPERATION_PAYMENT,
            'amount' => -25,
        ] )->assertForbidden();
        $this->postJson( '/api/customers/' . $customer->id . '/crud/account-history', [
            'general' => [ 'operation' => CustomerAccountHistory::OPERATION_DEDUCT, 'amount' => -25 ],
        ] )->assertForbidden();
        $this->assertSame( $before, $this->snapshot( $customer ) );

        $payment['value'] = 101;
        $this->postJson( '/api/orders/' . $orderId . '/payments', $payment )->assertForbidden();
        $this->assertSame( $before, $this->snapshot( $customer ) );

        // Payment and wallet debit happen even when asynchronous queuing is configured.
        config( ['queue.default' => 'database'] );
        $payment['value'] = 30;
        $response = $this->postJson( '/api/orders/' . $orderId . '/payments', $payment )->assertOk();
        $this->assertSame( 70.0, (float) $customer->fresh()->account_amount );
        $this->assertSame( 30.0, (float) $order->fresh()->tendered );
        $paymentId = $response->json( 'data.orderPayment.id' );
        $this->assertNotNull( $paymentId );
        $this->assertSame( 1, CustomerAccountHistory::where( 'customer_id', $customer->id )
            ->where( 'operation', CustomerAccountHistory::OPERATION_PAYMENT )->count() );
        // Resubmitting the unchanged partial payment must not debit the wallet again.
        $unchanged = $payload;
        $unchanged['products'][0]['id'] = $order->products()->firstOrFail()->id;
        $unchanged['payments'] = [
            ['id' => $paymentId, 'identifier' => OrderPayment::PAYMENT_ACCOUNT, 'value' => 30],
        ];
        $this->putJson( '/api/orders/' . $orderId, $unchanged )->assertOk();
        $this->assertSame( 70.0, (float) $customer->fresh()->account_amount );
        $this->assertSame( 1, CustomerAccountHistory::where( 'customer_id', $customer->id )
            ->where( 'operation', CustomerAccountHistory::OPERATION_PAYMENT )->count() );
        $afterPayment = $this->snapshot( $customer );

        // A split payment cannot exceed the available balance in aggregate.
        $payload['payments'] = [
            ['identifier' => OrderPayment::PAYMENT_ACCOUNT, 'value' => 40],
            ['identifier' => OrderPayment::PAYMENT_ACCOUNT, 'value' => 40],
        ];
        $this->postJson( '/api/orders', $payload )->assertForbidden();
        $this->assertSame( $afterPayment, $this->snapshot( $customer ) );

        // Existing wallet payments cannot be changed in place or moved to another order.
        $payload['payments'] = [
            ['id' => $paymentId, 'identifier' => OrderPayment::PAYMENT_ACCOUNT, 'value' => 40],
        ];
        $this->putJson( '/api/orders/' . $orderId, $payload )->assertForbidden();
        $this->assertSame( $afterPayment, $this->snapshot( $customer ) );
        $payload['payments'][0]['value'] = 30;
        $this->postJson( '/api/orders', $payload )->assertForbidden();
        $this->assertSame( $afterPayment, $this->snapshot( $customer ) );

        $duplicate = $unchanged;
        $duplicate['payments'][] = $duplicate['payments'][0];
        $this->putJson( '/api/orders/' . $orderId, $duplicate )->assertForbidden();
        $this->assertSame( $afterPayment, $this->snapshot( $customer ) );

        // Positive withdrawal/refund operations and genuine zero amounts retain their semantics.
        config( ['queue.default' => 'sync'] );
        $this->postJson( $walletUrl, [
            'operation' => CustomerAccountHistory::OPERATION_DEDUCT,
            'amount' => 10,
        ] )->assertOk();
        $this->postJson( $walletUrl, [
            'operation' => CustomerAccountHistory::OPERATION_REFUND,
            'amount' => 5,
        ] )->assertOk();
        $this->assertSame( 65.0, (float) $customer->fresh()->account_amount );
        $payment['value'] = 0;
        $this->postJson( '/api/orders/' . $orderId . '/payments', $payment )->assertOk();
        $this->assertSame( 65.0, (float) $customer->fresh()->account_amount );

        $paymentHistoryBefore = CustomerAccountHistory::where( 'customer_id', $customer->id )
            ->where( 'operation', CustomerAccountHistory::OPERATION_PAYMENT )->count();
        $payload['payments'] = [
            ['identifier' => OrderPayment::PAYMENT_ACCOUNT, 'value' => 20],
            ['identifier' => OrderPayment::PAYMENT_ACCOUNT, 'value' => 30],
            ['identifier' => OrderPayment::PAYMENT_CASH, 'value' => 30],
        ];
        $splitOrderId = $this->postJson( '/api/orders', $payload )->assertOk()->json( 'data.order.id' );
        $splitOrder = Order::findOrFail( $splitOrderId );
        $this->assertSame( Order::PAYMENT_PAID, $splitOrder->payment_status );
        $this->assertSame( 80.0, (float) $splitOrder->tendered );
        $this->assertSame( 15.0, (float) $customer->fresh()->account_amount );
        $this->assertSame( $paymentHistoryBefore + 2, CustomerAccountHistory::where( 'customer_id', $customer->id )
            ->where( 'operation', CustomerAccountHistory::OPERATION_PAYMENT )->count() );
    }

    private function snapshot( Customer $customer ): array
    {
        return [
            (float) $customer->fresh()->account_amount,
            CustomerAccountHistory::where( 'customer_id', $customer->id )->count(),
            Order::count(),
            OrderPayment::count(),
            AccountingJournal::count(),
        ];
    }
}
