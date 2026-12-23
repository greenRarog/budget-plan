<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // Открыто хранятся только служебные поля. Состояние бюджета — одна зашифрованная запись.
        Schema::create('budgets', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->foreignUuid('user_id')->unique()->constrained()->cascadeOnDelete();
            // Ключ данных, обёрнутый ключом бюджета из сервиса ключей. Открытого ключа в базе нет.
            $table->text('wrapped_key');
            $table->unsignedInteger('key_version')->default(1);
            $table->unsignedBigInteger('state_version')->default(1);
            $table->text('state');
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('budgets');
    }
};
