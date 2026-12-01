<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    public function up(): void
    {
        DB::table('service_domains')->where('code', 'sppd')->update([
            'name' => 'Laras',
            'description' => 'Layanan Administrasi Perjalanan Dinas',
            'updated_at' => now(),
        ]);
    }

    public function down(): void
    {
        DB::table('service_domains')->where('code', 'sppd')->update([
            'name' => 'Perjalanan Dinas',
            'description' => 'Pengajuan Surat Permohonan Perjalanan Dinas.',
            'updated_at' => now(),
        ]);
    }
};
