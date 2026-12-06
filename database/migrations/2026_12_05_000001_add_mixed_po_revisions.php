<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('tpo_detail', function (Blueprint $table) {
            $table->string('po_type', 1)->nullable();
        });

        Schema::create('tpo_revision', function (Blueprint $table) {
            $table->string('client_id', 50);
            $table->string('po_number', 50);
            $table->date('po_date');
            $table->longText('details');
            $table->float('persentase_supplier');
            $table->timestamp('created_at')->nullable();
            $table->string('created_by', 150)->nullable();
            $table->primary(['client_id', 'po_number', 'po_date']);
        });
        Schema::create('tpo_number_lock', function (Blueprint $table) {
            $table->unsignedTinyInteger('id')->primary();
        });
        DB::table('tpo_number_lock')->insert(['id' => 1]);
    }

    public function down(): void
    {
        if (DB::table('tpo_revision')->exists() || DB::table('tpo_detail')->whereNotNull('po_type')->exists()) {
            throw new RuntimeException('Rollback dibatalkan karena data PO campuran atau revisi sudah tersimpan.');
        }
        Schema::dropIfExists('tpo_number_lock');
        Schema::dropIfExists('tpo_revision');
        Schema::table('tpo_detail', function (Blueprint $table) {
            $table->dropColumn('po_type');
        });
    }
};
