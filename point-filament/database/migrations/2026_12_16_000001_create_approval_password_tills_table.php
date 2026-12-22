<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('approval_password_tills', function (Blueprint $table): void {
            $table->foreignId('tenant_id')->constrained('tenants')->cascadeOnDelete();
            $table->foreignId('approval_password_id')->constrained('approval_passwords')->cascadeOnDelete();
            $table->foreignId('till_id')->constrained('tills')->cascadeOnDelete();
            $table->timestamps();
            $table->primary(['tenant_id', 'approval_password_id', 'till_id']);
            $table->index(['tenant_id', 'till_id']);
        });

        if (Schema::hasTable('approval_passwords') && Schema::hasTable('tills')) {
            $assignments = DB::table('approval_passwords')
                ->join('tills', 'tills.tenant_id', '=', 'approval_passwords.tenant_id')
                ->where('tills.is_active', true)
                ->whereNull('tills.deleted_at')
                ->select('approval_passwords.tenant_id', 'approval_passwords.id as approval_password_id', 'tills.id as till_id')
                ->orderBy('approval_passwords.id')
                ->get()
                ->map(fn (object $row): array => [
                    'tenant_id' => $row->tenant_id,
                    'approval_password_id' => $row->approval_password_id,
                    'till_id' => $row->till_id,
                    'created_at' => now(),
                    'updated_at' => now(),
                ]);

            foreach ($assignments->chunk(500) as $chunk) {
                DB::table('approval_password_tills')->insert($chunk->all());
            }
        }
    }

    public function down(): void
    {
        Schema::dropIfExists('approval_password_tills');
    }
};
