<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Team account lockout: after too many wrong passwords / authenticator codes the account is
 * locked until an admin (or `php artisan admin:unlock`) unlocks it.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('users', function (Blueprint $table) {
            $table->unsignedTinyInteger('failed_login_attempts')->default(0)->after('remember_token');
            $table->timestamp('last_failed_login_at')->nullable()->after('failed_login_attempts');
            $table->timestamp('locked_at')->nullable()->after('last_failed_login_at');
            $table->string('locked_reason', 20)->nullable()->after('locked_at'); // password | 2fa
        });
    }

    public function down(): void
    {
        Schema::table('users', function (Blueprint $table) {
            $table->dropColumn(['failed_login_attempts', 'last_failed_login_at', 'locked_at', 'locked_reason']);
        });
    }
};
