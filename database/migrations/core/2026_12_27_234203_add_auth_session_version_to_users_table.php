<?php

use App\Classes\Schema;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;

return new class extends Migration
{
    public function runOnMultiStore()
    {
        return false;
    }

    public function up(): void
    {
        if ( Schema::hasTable( 'nexopos_users' ) && ! Schema::hasColumn( 'nexopos_users', 'auth_session_version' ) ) {
            Schema::table( 'nexopos_users', function ( Blueprint $table ) {
                $table->string( 'auth_session_version', 40 )->nullable();
            } );
        }
    }

    public function down(): void
    {
        if ( Schema::hasTable( 'nexopos_users' ) && Schema::hasColumn( 'nexopos_users', 'auth_session_version' ) ) {
            Schema::table( 'nexopos_users', function ( Blueprint $table ) {
                $table->dropColumn( 'auth_session_version' );
            } );
        }
    }
};
