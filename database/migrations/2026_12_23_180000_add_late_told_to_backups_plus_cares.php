<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('bakplus_cares', function (Blueprint $table): void {
            // When people were told that there was no good backup for days. Empty again after a good one.
            $table->dateTime('late_told_at')->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('bakplus_cares', fn (Blueprint $table) => $table->dropColumn('late_told_at'));
    }
};
