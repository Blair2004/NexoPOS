<?php

namespace Tests\Feature;

use App\Models\Role;
use App\Models\User;
use App\Models\UserRoleRelation;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Storage;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

class PrivateCrudExportTest extends TestCase
{
    use DatabaseTransactions;

    public function test_export_is_private_owner_bound_permission_checked_and_single_use(): void
    {
        $disk = Storage::fake( 'local' );
        $owner = $this->createUser( Role::ADMIN );
        $other = $this->createUser( Role::ADMIN );
        $unprivileged = $this->createUser( Role::USER );

        Sanctum::actingAs( $unprivileged, [ '*' ] );
        $this->postJson( '/api/crud/ns.payments-types/export' )->assertForbidden();
        $this->assertSame( [], $disk->allFiles() );

        Sanctum::actingAs( $owner, [ '*' ] );
        $first = $this->postJson( '/api/crud/ns.payments-types/export' )->assertOk()->json( 'url' );
        $second = $this->postJson( '/api/crud/ns.payments-types/export' )->assertOk()->json( 'url' );
        $this->assertNotSame( $first, $second );
        $files = $disk->allFiles( 'private/crud-exports' );
        $this->assertCount( 2, $files );
        $this->assertSame( [], $disk->allFiles( 'public/exports' ) );

        // Clear the API guard and exercise the real web download route.
        Auth::forgetGuards();
        Auth::shouldUse( 'web' );
        $this->getJson( $first )->assertUnauthorized();

        $this->actingAs( $other, 'web' )->getJson( $first )->assertNotFound();
        $this->actingAs( $owner, 'web' )->get( $first )->assertOk()->assertDownload();
        $this->getJson( $first )->assertNotFound();

        Auth::forgetGuards();
        Sanctum::actingAs( $owner, [ '*' ] );
        $expiring = $this->postJson( '/api/crud/ns.payments-types/export' )->assertOk()->json( 'url' );
        $this->travel( 6 )->minutes();
        $this->actingAs( $owner, 'web' )->getJson( $expiring )->assertNotFound();
        $this->travelBack();

        // Even the creator cannot use an outstanding link after losing read access.
        UserRoleRelation::where( 'user_id', $owner->id )->delete();
        $owner->assignRole( Role::USER );
        $this->actingAs( $owner->fresh(), 'web' )->getJson( $second )->assertForbidden();
    }

    public function test_legacy_export_migration_preserves_data_outside_public_directory(): void
    {
        $disk = Storage::fake( 'local' );
        $oldPath = 'public/exports/customers-2026-12-18-010203.csv';
        $otherPath = 'public/exports/unrelated.csv';
        $disk->put( $oldPath, 'legacy-csv' );
        $disk->put( $otherPath, 'unrelated' );

        // Simulate the standard public/storage link without touching the real web root.
        $publicLink = $disk->path( 'public-link' );
        symlink( $disk->path( 'public' ), $publicLink );
        $publicFile = $publicLink . '/exports/' . basename( $oldPath );
        $this->assertFileExists( $publicFile );

        $migration = require base_path( 'database/migrations/create/2026_12_28_011112_quarantine_legacy_public_csv_exports.php' );
        $migration->up();
        $migration->up();

        $disk->assertMissing( $oldPath );
        $this->assertFileDoesNotExist( $publicFile );
        unlink( $publicLink );
        $disk->assertExists( $otherPath );
        $files = $disk->allFiles( 'private/legacy-crud-exports' );
        $this->assertCount( 1, $files );
        $this->assertSame( 'legacy-csv', $disk->get( $files[0] ) );
        $migration->down();
        $disk->assertMissing( $oldPath );
        $disk->assertExists( $files[0] );
    }

    private function createUser( string $role ): User
    {
        $user = User::factory()->make( [
            'username' => fake()->unique()->userName(),
            'active' => true,
        ] );
        unset( $user->email_verified_at );
        User::withoutEvents( fn () => $user->save() );
        $user->assignRole( $role );

        return $user;
    }
}
