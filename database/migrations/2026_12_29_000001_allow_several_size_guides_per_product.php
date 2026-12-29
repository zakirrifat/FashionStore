<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('product_size_guide', function (Blueprint $table) {
            $table->id();   // also the order the guides are shown in
            $table->foreignId('product_id')->constrained()->cascadeOnDelete();
            $table->foreignId('size_guide_id')->constrained()->cascadeOnDelete();
            $table->unique(['product_id', 'size_guide_id']);
        });

        // Keep the guide each product already has.
        DB::table('product_size_guide')->insertUsing(
            ['product_id', 'size_guide_id'],
            DB::table('products')->whereNotNull('size_guide_id')->select('id', 'size_guide_id'),
        );

        Schema::table('products', fn (Blueprint $t) => $t->dropConstrainedForeignId('size_guide_id'));
    }

    public function down(): void
    {
        Schema::table('products', function (Blueprint $table) {
            $table->foreignId('size_guide_id')->nullable()->constrained()->nullOnDelete();
        });

        // A product can only hold one guide again: keep its first.
        foreach (DB::table('product_size_guide')->orderByDesc('id')->get() as $row) {
            DB::table('products')->where('id', $row->product_id)->update(['size_guide_id' => $row->size_guide_id]);
        }

        Schema::dropIfExists('product_size_guide');
    }
};
