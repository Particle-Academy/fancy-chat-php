<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::connection(config('fancy-chat.connection'))->table('fancy_chat_hitl', function (Blueprint $table): void {
            $table->string('turn_id', 128)->nullable()->index();
            $table->bigInteger('expires_at_ms')->nullable()->index();
        });
    }

    public function down(): void
    {
        Schema::connection(config('fancy-chat.connection'))->table('fancy_chat_hitl', function (Blueprint $table): void {
            $table->dropIndex(['turn_id']);
            $table->dropIndex(['expires_at_ms']);
            $table->dropColumn(['turn_id', 'expires_at_ms']);
        });
    }
};
