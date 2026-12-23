<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // Документ целиком лежит в одной зашифрованной записи. Открыты только номер и служебные поля.
        Schema::create('documents', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->foreignUuid('budget_id')->constrained()->cascadeOnDelete();
            $table->unsignedInteger('number');
            // Случайная метка запроса: повтор после потери связи не создаёт второй документ.
            $table->uuid('request_key');
            $table->text('record');
            $table->timestamps();
            $table->unique(['budget_id', 'number']);
            $table->unique(['budget_id', 'request_key']);
        });

        // Незаконченный ввод. Один на бюджет, тоже зашифрован.
        Schema::create('drafts', function (Blueprint $table) {
            $table->foreignUuid('budget_id')->primary()->constrained()->cascadeOnDelete();
            $table->unsignedBigInteger('version')->default(1);
            $table->text('record');
            $table->timestamps();
        });

        // Правило базы: документы добавляются только в конец, менять и удалять можно только последний (R09).
        // Оно действует независимо от кода приложения.
        DB::unprepared(<<<'SQL'
            CREATE OR REPLACE FUNCTION documents_guard() RETURNS trigger AS $$
            BEGIN
                IF TG_OP = 'INSERT' THEN
                    IF NEW.number <> COALESCE((SELECT MAX(number) FROM documents WHERE budget_id = NEW.budget_id), 0) + 1 THEN
                        RAISE EXCEPTION 'documents: number must follow the last one' USING ERRCODE = 'check_violation';
                    END IF;
                    RETURN NEW;
                END IF;
                IF EXISTS (SELECT 1 FROM documents WHERE budget_id = OLD.budget_id AND number > OLD.number) THEN
                    RAISE EXCEPTION 'documents: only the last document can be changed or deleted' USING ERRCODE = 'check_violation';
                END IF;
                IF TG_OP = 'UPDATE' THEN
                    IF NEW.number <> OLD.number OR NEW.budget_id <> OLD.budget_id THEN
                        RAISE EXCEPTION 'documents: number and budget are fixed' USING ERRCODE = 'check_violation';
                    END IF;
                    RETURN NEW;
                END IF;
                RETURN OLD;
            END;
            $$ LANGUAGE plpgsql;

            CREATE TRIGGER documents_guard BEFORE INSERT OR UPDATE OR DELETE ON documents
                FOR EACH ROW EXECUTE FUNCTION documents_guard();
        SQL);
    }

    public function down(): void
    {
        Schema::dropIfExists('drafts');
        Schema::dropIfExists('documents');
        DB::unprepared('DROP FUNCTION IF EXISTS documents_guard()');
    }
};
