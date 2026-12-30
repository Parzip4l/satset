<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('it_assets', function (Blueprint $table) {
            $table->uuid('public_id')->nullable()->unique();
        });

        DB::table('it_assets')->select('id')->whereNull('public_id')->eachById(function ($asset) {
            DB::table('it_assets')->where('id', $asset->id)->update(['public_id' => (string) Str::uuid7()]);
        });

        Schema::table('it_assets', function (Blueprint $table) {
            $table->uuid('public_id')->nullable(false)->change();
        });
    }

    public function down(): void
    {
        Schema::table('it_assets', function (Blueprint $table) {
            $table->dropUnique(['public_id']);
            $table->dropColumn('public_id');
        });
    }
};
