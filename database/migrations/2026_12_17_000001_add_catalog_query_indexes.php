<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Indexes for the columns the shop filters and sorts on, so product lists stay fast as the catalogue grows.
 * (Foreign keys and unique columns already have their own indexes.)
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('products', function (Blueprint $table) {
            $table->index(['status', 'is_featured', 'created_at']); // visible products, featured first, newest first
            $table->index(['status', 'published_at']);              // Product::visible()
        });

        Schema::table('product_variants', fn (Blueprint $table) => $table->index('size'));   // size filter
        Schema::table('product_colours', fn (Blueprint $table) => $table->index('name'));    // colour filter
        Schema::table('users', fn (Blueprint $table) => $table->index('role'));              // customers / team lists
    }

    public function down(): void
    {
        Schema::table('products', function (Blueprint $table) {
            $table->dropIndex(['status', 'is_featured', 'created_at']);
            $table->dropIndex(['status', 'published_at']);
        });

        Schema::table('product_variants', fn (Blueprint $table) => $table->dropIndex(['size']));
        Schema::table('product_colours', fn (Blueprint $table) => $table->dropIndex(['name']));
        Schema::table('users', fn (Blueprint $table) => $table->dropIndex(['role']));
    }
};
