<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration {
    public function up(): void
    {
        Schema::create('providelabs_backups', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->unsignedBigInteger('requested_by')->index();
            $table->string('kind', 12);
            $table->string('status', 20)->index();
            $table->string('disk', 100);
            $table->string('object_path', 255);
            $table->unsignedBigInteger('bytes')->nullable();
            $table->string('sha256', 64)->nullable();
            $table->string('failure', 255)->nullable();
            $table->timestamp('expires_at')->nullable()->index();
            $table->timestamps();
        });
        Schema::create('providelabs_backup_events', function (Blueprint $table) {
            $table->id();
            $table->uuid('backup_id')->nullable()->index();
            $table->unsignedBigInteger('user_id')->nullable()->index();
            $table->string('action', 40);
            $table->timestamp('created_at');
        });
    }
    public function down(): void
    {
        Schema::dropIfExists('providelabs_backup_events');
        Schema::dropIfExists('providelabs_backups');
    }
};
