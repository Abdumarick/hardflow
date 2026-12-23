<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('production_batches', function (Blueprint $table) {
            $table->id();
            $table->uuid('request_id')->unique();
            $table->foreignId('business_id')->constrained()->restrictOnDelete();
            $table->foreignId('branch_id')->constrained()->restrictOnDelete();
            $table->foreignId('site_id')->constrained('production_sites')->restrictOnDelete();
            $table->foreignId('product_id')->constrained()->restrictOnDelete();
            $table->date('produced_on');
            $table->date('review_on');
            $table->unsignedInteger('produced');
            $table->unsignedInteger('damaged')->default(0);
            $table->string('note')->nullable();
            $table->foreignId('recorded_by')->constrained('users')->restrictOnDelete();
            $table->timestamp('reviewed_at')->nullable();
            $table->foreignId('reviewed_by')->nullable()->constrained('users')->restrictOnDelete();
            $table->unsignedInteger('rejected')->default(0);
            $table->foreignId('movement_id')->nullable()->unique()->constrained('production_movements')->restrictOnDelete();
            $table->timestamps();
            $table->index(['branch_id', 'produced_on']);
            $table->index(['branch_id', 'reviewed_at', 'review_on']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('production_batches');
    }
};
