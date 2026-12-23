<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('stock_checks', function (Blueprint $table) {
            $table->id();
            $table->foreignId('sale_id')->unique()->constrained()->cascadeOnDelete();
            $table->foreignId('assigned_to')->nullable()->constrained('users')->nullOnDelete();
            $table->foreignId('credit_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('credit_at')->nullable();
            $table->json('lines')->nullable();
            $table->unsignedInteger('revision')->default(0);
            $table->timestamps();
        });

        foreach (['stock.manage' => ['owner', 'storekeeper'], 'stock.authorize_credit' => ['owner']] as $slug => $roles) {
            DB::table('permissions')->insertOrIgnore(['slug' => $slug, 'name' => str($slug)->replace('.', ' ')->headline()->toString(),
                'module' => 'stock', 'created_at' => now(), 'updated_at' => now()]);
            $id = DB::table('permissions')->where('slug', $slug)->value('id');
            foreach (DB::table('roles')->where('is_system', true)->whereIn('slug', $roles)->pluck('id') as $role) {
                DB::table('role_permissions')->insertOrIgnore(['role_id' => $role, 'permission_id' => $id, 'created_at' => now(), 'updated_at' => now()]);
            }
        }
    }

    public function down(): void
    {
        Schema::dropIfExists('stock_checks');
        $ids = DB::table('permissions')->whereIn('slug', ['stock.manage', 'stock.authorize_credit'])->pluck('id');
        DB::table('role_permissions')->whereIn('permission_id', $ids)->delete();
        DB::table('permissions')->whereIn('id', $ids)->delete();
    }
};
