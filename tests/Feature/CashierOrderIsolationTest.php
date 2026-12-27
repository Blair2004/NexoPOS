<?php

namespace Tests\Feature;

use App\Classes\Cache;
use App\Models\Coupon;
use App\Models\Customer;
use App\Models\Order;
use App\Models\OrderCoupon;
use App\Models\Role;
use App\Models\User;
use App\Services\OrderAccessService;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Str;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

class CashierOrderIsolationTest extends TestCase
{
    use DatabaseTransactions;

    public function test_pending_order_lists_details_and_exports_respect_order_scope(): void
    {
        $cashier = $this->makeCashier();
        $otherCashier = $this->makeCashier();
        $customer = Customer::factory()->create();

        Sanctum::actingAs( $cashier, [ '*' ] );
        $this->assertTrue( Gate::allows( OrderAccessService::POS_READ_OWN ) );
        $this->assertFalse( Gate::any( [ OrderAccessService::READ_ALL, OrderAccessService::POS_READ_ALL ] ) );

        $orders = [];
        foreach ( [
            'ns.hold-orders' => Order::PAYMENT_HOLD,
            'ns.unpaid-orders' => Order::PAYMENT_UNPAID,
            'ns.partially-paid-orders' => Order::PAYMENT_PARTIALLY,
        ] as $identifier => $status ) {
            $orders[$identifier] = [
                $this->createOrder( $cashier, $customer, $status ),
                $this->createOrder( $otherCashier, $customer, $status ),
            ];
        }

        foreach ( $orders as $identifier => [ $own, $foreign ] ) {
            $url = '/api/crud/' . $identifier;
            foreach ( [ '', '?active=code' ] as $query ) {
                $response = $this->getJson( $url . $query )->assertOk()->assertJsonCount( 1, 'data' );
                $response->assertJsonPath( 'data.0.id', $own->id );
                $csv = $this->export( $url . '/export' . $query, [ $own->id, $foreign->id ] );
                $this->assertStringContainsString( $own->code, $csv );
                $this->assertStringNotContainsString( $foreign->code, $csv );
                $all = $this->export( $url . '/export' . $query, [] );
                $this->assertStringContainsString( $own->code, $all );
                $this->assertStringNotContainsString( $foreign->code, $all );
            }
            $this->getJson( $url . '/' . $own->id )->assertOk()->assertJsonPath( 'id', $own->id );
            $this->getJson( $url . '/' . $foreign->id )->assertNotFound();
            $this->postJson( $url . '/export', [ 'entries' => [ $foreign->id ] ] )->assertForbidden();
        }

        $manager = $this->makeUser();
        $role = Role::create( [ 'namespace' => 'test.pos-all-orders.' . Str::random( 8 ), 'name' => 'POS All Orders' ] );
        $role->addPermissions( OrderAccessService::POS_READ_ALL );
        $manager->assignRole( $role->namespace );
        Sanctum::actingAs( $manager, [ '*' ] );
        $this->assertTrue( Gate::allows( OrderAccessService::POS_READ_ALL ) );
        foreach ( $orders as $identifier => [ $own, $foreign ] ) {
            $url = '/api/crud/' . $identifier;
            $query = http_build_query( [ 'active' => 'code', 'queryFilters' => json_encode( [ 'nexopos_orders.customer_id' => $customer->id ] ) ] );
            $result = $this->getJson( $url . '?' . $query )->assertOk()->assertJsonCount( 2, 'data' );
            $this->assertEqualsCanonicalizing( [ $own->id, $foreign->id ], array_column( $result->json( 'data' ), 'id' ) );
            $this->getJson( $url . '/' . $foreign->id )->assertOk()->assertJsonPath( 'id', $foreign->id );
        }
    }

    public function test_customer_and_dashboard_order_lists_and_customer_relations_respect_order_scope(): void
    {
        $cashier = $this->makeCashier();
        $otherCashier = $this->makeCashier();
        $customer = Customer::factory()->create();
        $own = $this->createOrder( $cashier, $customer, Order::PAYMENT_PAID );
        $foreign = $this->createOrder( $otherCashier, $customer, Order::PAYMENT_PAID );
        Sanctum::actingAs( $cashier, [ '*' ] );

        foreach ( [ '/api/customers/' . $customer->id . '/orders', '/api/dashboard/recent-orders' ] as $url ) {
            $this->getJson( $url )->assertOk()->assertJsonCount( 1 )->assertJsonPath( '0.id', $own->id );
        }
        $this->getJson( '/api/crud/ns.customers/' . $customer->id . '?with-relations=orders' )
            ->assertOk()->assertJsonCount( 1, 'orders' )->assertJsonPath( 'orders.0.id', $own->id );
        foreach ( [ '/api/orders/' . $foreign->id, '/api/crud/ns.orders/' . $foreign->id, '/api/crud/ns.customers-orders/' . $foreign->id ] as $url ) {
            $this->getJson( $url )->assertForbidden();
        }
        $this->getJson( '/api/pos/orders/' . $foreign->id )->assertNotFound();

        $viewer = $this->makeUser();
        $viewerRole = Role::create( [ 'namespace' => 'test.customer-viewer.' . Str::random( 8 ), 'name' => 'Customers and dashboard' ] );
        $viewerRole->addPermissions( [ 'read.dashboard', 'nexopos.read.customers' ] );
        $viewer->assignRole( $viewerRole->namespace );
        Sanctum::actingAs( $viewer, [ '*' ] );
        $this->assertFalse( Gate::any( [ OrderAccessService::READ_ALL, OrderAccessService::POS_READ_ALL, OrderAccessService::POS_READ_OWN ] ) );
        foreach ( [ '/api/customers/' . $customer->id . '/orders', '/api/dashboard/recent-orders' ] as $url ) {
            $this->getJson( $url )->assertOk()->assertJsonCount( 0 );
        }
        $this->getJson( '/api/crud/ns.customers/' . $customer->id . '?with-relations=orders' )
            ->assertOk()->assertJsonCount( 0, 'orders' );

        Sanctum::actingAs( User::whereHas( 'roles', fn( $query ) => $query->where( 'namespace', Role::ADMIN ) )->firstOrFail(), [ '*' ] );
        foreach ( [ '/api/customers/' . $customer->id . '/orders', '/api/dashboard/recent-orders' ] as $url ) {
            $this->getJson( $url )->assertOk()->assertJsonFragment( [ 'id' => $own->id, 'code' => $own->code ] )->assertJsonFragment( [ 'id' => $foreign->id, 'code' => $foreign->code ] );
        }
    }

    public function test_coupon_order_history_is_scoped_by_order_owner(): void
    {
        $cashier = $this->makeCashier();
        $otherCashier = $this->makeCashier();
        $customer = Customer::factory()->create();
        $own = $this->createOrder( $cashier, $customer, Order::PAYMENT_PAID );
        $foreign = $this->createOrder( $otherCashier, $customer, Order::PAYMENT_PAID );
        $coupon = Coupon::factory()->create();
        $ownCoupon = $this->createOrderCoupon( $own, $coupon, $cashier );
        $foreignCoupon = $this->createOrderCoupon( $foreign, $coupon, $otherCashier );
        Sanctum::actingAs( $cashier, [ '*' ] );

        foreach ( [ 'ns.coupons-orders-history', 'ns.customers-coupons-history' ] as $identifier ) {
            $url = '/api/crud/' . $identifier;
            $result = $this->getJson( $url . '?active=code' )->assertOk()->assertJsonCount( 1, 'data' );
            $result->assertJsonPath( 'data.0.id', $ownCoupon );
            $this->getJson( $url . '/' . $foreignCoupon . '?with-relations=order' )->assertNotFound();
            $this->getJson( $url . '/' . $ownCoupon . '?with-relations=order' )->assertOk()->assertJsonPath( 'order.id', $own->id );
            $this->postJson( $url . '/export?active=code', [ 'entries' => [ $foreignCoupon ] ] )->assertForbidden();
        }
    }

    private function makeUser(): User
    {
        $user = User::factory()->make( [ 'username' => Str::random( 16 ), 'active' => true ] );
        unset( $user->email_verified_at );
        $user->save();

        return $user;
    }

    private function makeCashier(): User
    {
        $user = $this->makeUser();
        $user->assignRole( Role::STORECASHIER );

        return $user;
    }

    private function createOrder( User $user, Customer $customer, string $status ): Order
    {
        $id = Order::query()->insertGetId( [
            'code' => 'TEST-' . Str::random( 12 ),
            'type' => Order::TYPE_TAKEAWAY,
            'payment_status' => $status,
            'author_id' => $user->id,
            'customer_id' => $customer->id,
            'created_at' => now(),
            'updated_at' => now(),
        ] );

        return Order::findOrFail( $id );
    }

    private function createOrderCoupon( Order $order, Coupon $coupon, User $user ): int
    {
        return OrderCoupon::query()->insertGetId( [
            'code' => $coupon->code,
            'name' => $coupon->name,
            'customer_coupon_id' => 1,
            'coupon_id' => $coupon->id,
            'order_id' => $order->id,
            'type' => $coupon->type,
            'discount_value' => $coupon->discount_value,
            'author_id' => $user->id,
            'created_at' => now(),
            'updated_at' => now(),
        ] );
    }

    private function export( string $url, array $entries ): string
    {
        $response = $this->postJson( $url, compact( 'entries' ) )->assertOk();
        $hash = basename( $response->json( 'url' ) );
        $relativePath = Cache::get( $hash );
        $this->assertNotNull( $relativePath );
        $path = storage_path( 'app/public/' . $relativePath );
        $this->assertFileExists( $path );
        $contents = file_get_contents( $path );
        unlink( $path );
        Cache::forget( $hash );

        return $contents;
    }
}
