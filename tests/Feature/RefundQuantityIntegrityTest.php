<?php

namespace Tests\Feature;

use App\Models\Customer;
use App\Models\CustomerAccountHistory;
use App\Models\Order;
use App\Models\OrderPayment;
use App\Models\OrderProduct;
use App\Models\OrderProductRefund;
use App\Models\OrderRefund;
use App\Models\Role;
use App\Models\User;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Str;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

class RefundQuantityIntegrityTest extends TestCase
{
    use DatabaseTransactions;

    public function test_duplicate_lines_cannot_exceed_remaining_quantity_and_have_no_side_effects(): void
    {
        [ $order, $line, $customer ] = $this->createSale( 5 );
        $initialCredit = $customer->account_amount;
        $this->postRefund( $order, [ $this->line( $line, 3 ), $this->line( $line, 3 ) ] )->assertForbidden();
        $this->assertEquals( 5, $line->fresh()->quantity );
        $this->assertSame( 0, OrderRefund::where( 'order_id', $order->id )->count() );
        $this->assertSame( 0, OrderProductRefund::where( 'order_id', $order->id )->count() );
        $this->assertEquals( $initialCredit, $customer->fresh()->account_amount );
        $this->assertSame( 0, CustomerAccountHistory::where( 'customer_id', $customer->id )->count() );
    }

    public function test_valid_split_and_later_partial_refund_use_current_quantity_and_server_total(): void
    {
        [ $order, $line, $customer ] = $this->createSale( 5 );
        $initialCredit = $customer->account_amount;
        $this->postRefund( $order, [ $this->line( $line, 1 ), $this->line( $line, 2, OrderProductRefund::CONDITION_DAMAGED ) ] )->assertOk();
        $this->assertEquals( 2, $line->fresh()->quantity );
        $this->assertEquals( 3, OrderProductRefund::where( 'order_id', $order->id )->sum( 'quantity' ) );
        $this->assertEquals( 30, OrderRefund::where( 'order_id', $order->id )->sum( 'total' ) );
        $this->assertEquals( $initialCredit + 30, $customer->fresh()->account_amount );
        $this->postRefund( $order, [ $this->line( $line, 3 ) ] )->assertForbidden();
        $this->postRefund( $order, [ $this->line( $line, 2 ) ] )->assertOk();
        $this->assertEquals( 0, $line->fresh()->quantity );
        $this->assertEquals( 5, OrderProductRefund::where( 'order_id', $order->id )->sum( 'quantity' ) );
        $this->assertEquals( 50, OrderRefund::where( 'order_id', $order->id )->sum( 'total' ) );
        $this->assertEquals( $initialCredit + 50, $customer->fresh()->account_amount );
        $this->assertSame( Order::PAYMENT_REFUNDED, $order->fresh()->payment_status );
    }

    public function test_fractional_duplicates_and_foreign_order_lines(): void
    {
        [ $order, $line ] = $this->createSale( 0.3 );
        [ $otherOrder, $foreign ] = $this->createSale( 1 );
        $this->postRefund( $order, [ $this->line( $foreign, 1 ) ] )->assertNotFound();
        $this->assertEquals( 1, $foreign->fresh()->quantity );
        $this->assertSame( 0, OrderRefund::where( 'order_id', $otherOrder->id )->count() );
        $this->postRefund( $order, [ $this->line( $line, 0.300001 ) ] )->assertForbidden();
        $this->postRefund( $order, [ $this->line( $line, 0.1 ), $this->line( $line, 0.2 ) ] )->assertOk();
        $this->assertEquals( 0, $line->fresh()->quantity );
        $this->assertEqualsWithDelta( 0.3, OrderProductRefund::where( 'order_id', $order->id )->sum( 'quantity' ), 0.000001 );
    }

    private function createSale( float $quantity ): array
    {
        $admin = User::whereHas( 'roles', fn( $query ) => $query->where( 'namespace', Role::ADMIN ) )->firstOrFail();
        Sanctum::actingAs( $admin, [ '*' ] );
        $customer = Customer::factory()->create();
        $orderId = Order::query()->insertGetId( [
            'code' => 'TEST-' . Str::random( 12 ), 'type' => Order::TYPE_TAKEAWAY,
            'payment_status' => Order::PAYMENT_PAID, 'customer_id' => $customer->id,
            'author_id' => $admin->id, 'total' => $quantity * 10, 'subtotal' => $quantity * 10,
            'tendered' => $quantity * 10, 'created_at' => now(), 'updated_at' => now(),
        ] );
        $lineId = OrderProduct::query()->insertGetId( [
            'name' => 'Test custom product', 'order_id' => $orderId, 'product_id' => 0,
            'product_category_id' => 0, 'unit_id' => 0, 'unit_quantity_id' => 0,
            'quantity' => $quantity, 'unit_price' => 10, 'total_price' => $quantity * 10,
            'price_net' => 10, 'price_gross' => 10, 'created_at' => now(), 'updated_at' => now(),
        ] );

        return [ Order::findOrFail( $orderId ), OrderProduct::findOrFail( $lineId ), $customer ];
    }

    private function line( OrderProduct $line, float $quantity, string $condition = OrderProductRefund::CONDITION_UNSPOILED ): array
    {
        return [ 'id' => $line->id, 'quantity' => $quantity, 'unit_price' => 10, 'condition' => $condition, 'description' => 'Test refund' ];
    }

    private function postRefund( Order $order, array $products )
    {
        return $this->postJson( '/api/orders/' . $order->id . '/refund', [
            'payment' => [ 'identifier' => OrderPayment::PAYMENT_ACCOUNT ], 'products' => $products,
            'refund_shipping' => false, 'total' => 10000,
        ] );
    }
}
