<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    public function up(): void
    {
        // Смена ключа данных перешифровывает все листы бюджета, в том числе неизменяемые.
        // Правило базы пропускает это только внутри операции смены ключа и только если
        // меняется одна зашифрованная запись: номер, бюджет, метка запроса и время остаются прежними.
        // Удаление по-прежнему возможно только с конца.
        DB::unprepared(<<<'SQL'
            CREATE OR REPLACE FUNCTION documents_guard() RETURNS trigger AS $$
            BEGIN
                IF TG_OP = 'INSERT' THEN
                    IF NEW.number <> COALESCE((SELECT MAX(number) FROM documents WHERE budget_id = NEW.budget_id), 0) + 1 THEN
                        RAISE EXCEPTION 'documents: number must follow the last one' USING ERRCODE = 'check_violation';
                    END IF;
                    RETURN NEW;
                END IF;
                IF TG_OP = 'UPDATE' AND current_setting('budget_plan.rekey', true) = 'on' THEN
                    IF NEW.id <> OLD.id OR NEW.number <> OLD.number OR NEW.budget_id <> OLD.budget_id
                        OR NEW.request_key <> OLD.request_key
                        OR NEW.created_at IS DISTINCT FROM OLD.created_at
                        OR NEW.updated_at IS DISTINCT FROM OLD.updated_at THEN
                        RAISE EXCEPTION 'documents: re-encryption may change the record only' USING ERRCODE = 'check_violation';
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
        SQL);
    }

    public function down(): void
    {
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
        SQL);
    }
};
