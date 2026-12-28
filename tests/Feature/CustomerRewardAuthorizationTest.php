<?php

namespace Tests\Feature;

use App\Models\Coupon;
use App\Models\Customer;
use App\Models\CustomerGroup;
use App\Models\CustomerReward;
use App\Models\Order;
use App\Models\RewardSystem;
use App\Models\RewardSystemRule;
use App\Models\Role;
use App\Models\User;
use App\Services\CustomerService;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Str;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

class CustomerRewardAuthorizationTest extends TestCase
{
    use DatabaseTransactions;

    public function test_cashier_cannot_adjust_customer_reward_but_can_read_it(): void
    {
        $cashier = $this->createUser( Role::STORECASHIER );
        $customer = Customer::factory()->create();
        $reward = $this->createReward( $customer );
        Sanctum::actingAs( $cashier, [ '*' ] );
        $this->assertTrue( Gate::allows( 'nexopos.read.customers' ) );
        $this->assertFalse( Gate::allows( 'nexopos.update.rewards' ) );

        $this->getJson( '/api/customers/' . $customer->id . '/rewards' )->assertOk()->assertJsonPath( 'data.0.id', $reward->id );
        $this->getJson( '/api/crud/ns.customers-rewards/' . $reward->id )->assertOk();
        $this->putJson( '/api/crud/ns.customers-rewards/' . $reward->id, [ 'general' => [ 'points' => 99, 'target' => 100 ] ] )->assertForbidden();
        $this->deleteJson( '/api/crud/ns.customers-rewards/' . $reward->id )->assertForbidden();
        $this->postJson( '/api/crud/ns.customers-rewards', [ 'general' => [ 'points' => 99, 'target' => 100 ] ] )->assertForbidden();
        $this->postJson( '/api/crud/ns.customers-rewards/bulk-actions', [ 'action' => 'delete_selected', 'entries' => [ $reward->id ] ] )->assertForbidden();
        $this->assertEquals( 12, $reward->fresh()->points );
        $this->assertEquals( 200, $reward->fresh()->target );
    }

    public function test_user_without_customer_permission_cannot_read_reward_or_edit_it(): void
    {
        $customer = Customer::factory()->create();
        $reward = $this->createReward( $customer );
        $user = $this->createUser( Role::USER );
        Sanctum::actingAs( $user, [ '*' ] );
        $this->assertFalse( Gate::allows( 'nexopos.read.customers' ) );
        $this->getJson( '/api/crud/ns.customers-rewards/' . $reward->id )->assertForbidden();
        $this->putJson( '/api/crud/ns.customers-rewards/' . $reward->id, [ 'general' => [ 'points' => 999 ] ] )->assertForbidden();
        $this->assertEquals( 12, $reward->fresh()->points );
    }

    public function test_authorized_reward_manager_can_adjust_points_and_target(): void
    {
        $customer = Customer::factory()->create();
        $reward = $this->createReward( $customer );
        $role = Role::create( [ 'namespace' => 'test.reward-manager.' . Str::random( 8 ), 'name' => 'Reward Manager' ] );
        $role->addPermissions( [ 'nexopos.read.customers', 'nexopos.update.rewards' ] );
        $manager = $this->createUser( $role->namespace );
        Sanctum::actingAs( $manager, [ '*' ] );
        $this->assertTrue( Gate::allows( 'nexopos.update.rewards' ) );
        $this->putJson( '/api/crud/ns.customers-rewards/' . $reward->id, [ 'general' => [ 'points' => 25, 'target' => 150 ] ] )->assertOk();
        $this->assertEquals( 25, $reward->fresh()->points );
        $this->assertEquals( 150, $reward->fresh()->target );
    }

    public function test_automatic_reward_accrual_still_works_for_cashier_sales(): void
    {
        $cashier = $this->createUser( Role::STORECASHIER );
        Sanctum::actingAs( $cashier, [ '*' ] );
        $this->assertFalse( Gate::allows( 'nexopos.update.rewards' ) );
        $coupon = Coupon::factory()->create();
        $rewardSystem = RewardSystem::factory()->create( [ 'target' => 100, 'coupon_id' => $coupon->id ] );
        RewardSystemRule::factory()->create( [ 'reward_id' => $rewardSystem->id, 'from' => 0, 'to' => 100, 'reward' => 10 ] );
        $group = CustomerGroup::factory()->create( [ 'reward_system_id' => $rewardSystem->id ] );
        $customer = Customer::factory()->create( [ 'group_id' => $group->id ] );
        $sale = new Order;
        $sale->customer_id = $customer->id;
        $sale->total = 50;

        app( CustomerService::class )->computeReward( $sale );

        $this->assertEquals( 10, $customer->rewards()->where( 'reward_id', $rewardSystem->id )->firstOrFail()->points );
    }

    private function createUser( string $role ): User
    {
        $user = User::factory()->make( [ 'username' => Str::random( 16 ), 'active' => true ] );
        unset( $user->email_verified_at );
        $user->save();
        $user->assignRole( $role );

        return $user;
    }

    private function createReward( Customer $customer ): CustomerReward
    {
        $id = CustomerReward::query()->insertGetId( [
            'customer_id' => $customer->id,
            'reward_id' => 1,
            'reward_name' => 'Test reward',
            'points' => 12,
            'target' => 200,
            'created_at' => now(),
            'updated_at' => now(),
        ] );

        return CustomerReward::findOrFail( $id );
    }
}
