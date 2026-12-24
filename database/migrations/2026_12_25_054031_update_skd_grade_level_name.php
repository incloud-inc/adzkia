<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    /**
     * Run the migrations.
     */
    public function up(): void
    {
        DB::table('grade_levels')
            ->where(function ($query) {
                $query->where('value', 'SKD')
                    ->orWhere('name', 'SKD Kedinasan & CPNS');
            })
            ->update([
                'name' => 'SKD CPNS & Kedinasan',
                'updated_at' => now(),
            ]);
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        DB::table('grade_levels')
            ->where('value', 'SKD')
            ->where('name', 'SKD CPNS & Kedinasan')
            ->update([
                'name' => 'SKD Kedinasan & CPNS',
                'updated_at' => now(),
            ]);
    }
};
