<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/** Products in an "enquiry list" request: one price enquiry, several products with quantities. */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('price_enquiry_items', function (Blueprint $table) {
            $table->id();
            $table->foreignId('price_enquiry_id')->constrained()->cascadeOnDelete();
            $table->foreignId('product_id')->nullable()->constrained()->nullOnDelete();
            $table->foreignId('product_variant_id')->nullable()->constrained()->nullOnDelete();

            // Snapshot of what was asked about, kept even if the product is later deleted
            $table->string('product_name');
            $table->string('colour')->nullable();
            $table->string('size')->nullable();
            $table->string('sku')->nullable();
            $table->unsignedInteger('quantity')->nullable(); // pieces; empty = not decided yet
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('price_enquiry_items');
    }
};
