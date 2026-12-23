<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('products', function (Blueprint $table) {
            $table->boolean('is_manufactured')->default(false);
        });

        Schema::create('production_sites', function (Blueprint $table) {
            $table->id();
            $table->foreignId('business_id')->constrained()->restrictOnDelete();
            $table->foreignId('branch_id')->constrained()->restrictOnDelete();
            $table->string('name', 120);
            $table->string('code', 32);
            $table->string('location')->nullable();
            $table->foreignId('supervisor_id')->nullable()->constrained('users')->nullOnDelete();
            $table->unsignedSmallInteger('curing_days')->default(3);
            $table->boolean('is_active')->default(true);
            $table->timestamps();
            $table->unique(['branch_id', 'code']);
            $table->unique(['branch_id', 'name']);
        });

        Schema::create('production_stocks', function (Blueprint $table) {
            $table->id();
            $table->foreignId('business_id')->constrained()->restrictOnDelete();
            $table->foreignId('branch_id')->constrained()->restrictOnDelete();
            $table->foreignId('site_id')->constrained('production_sites')->restrictOnDelete();
            $table->foreignId('product_id')->constrained()->restrictOnDelete();
            $table->decimal('quantity', 18, 4);
            $table->decimal('average_cost', 18, 2);
            $table->timestamps();
            $table->unique(['site_id', 'product_id']);
            $table->index(['branch_id', 'product_id']);
        });

        Schema::create('production_movements', function (Blueprint $table) {
            $table->id();
            $table->uuid('request_id')->unique();
            $table->foreignId('business_id')->constrained()->restrictOnDelete();
            $table->foreignId('branch_id')->constrained()->restrictOnDelete();
            $table->foreignId('product_id')->constrained()->restrictOnDelete();
            $table->string('type', 20);
            // On a transfer, an empty endpoint represents the branch's main store.
            $table->foreignId('from_site_id')->nullable()->constrained('production_sites')->restrictOnDelete();
            $table->foreignId('to_site_id')->nullable()->constrained('production_sites')->restrictOnDelete();
            $table->decimal('quantity', 18, 4);
            $table->decimal('unit_cost', 18, 2);
            $table->foreignId('performed_by')->constrained('users')->restrictOnDelete();
            $table->string('note')->nullable();
            $table->timestamps();
            $table->index(['branch_id', 'id']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('production_movements');
        Schema::dropIfExists('production_stocks');
        Schema::dropIfExists('production_sites');
        Schema::table('products', fn (Blueprint $table) => $table->dropColumn('is_manufactured'));
    }
};
