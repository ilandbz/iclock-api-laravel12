<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Migración aditiva y segura para despliegues existentes:
     * - Agrega columna sincronizado_at (nullable) para evitar reenvíos duplicados a la nube.
     * - Agrega índice compuesto no-único en (numero_documento, fecha) para acelerar deduplicación
     *   sin fallar si existen filas históricas duplicadas en alguna sede.
     */
    public function up(): void
    {
        if (!Schema::hasTable('marcaciones')) {
            return;
        }

        Schema::table('marcaciones', function (Blueprint $table) {
            if (!Schema::hasColumn('marcaciones', 'sincronizado_at')) {
                $table->timestamp('sincronizado_at')->nullable()->after('ip');
                $table->index('sincronizado_at', 'marcaciones_sincronizado_at_index');
            }
        });

        try {
            Schema::table('marcaciones', function (Blueprint $table) {
                $table->index(['numero_documento', 'fecha'], 'marcaciones_doc_fecha_index');
            });
        } catch (\Throwable) {
            // El índice ya existe en esta instancia
        }
    }

    public function down(): void
    {
        if (!Schema::hasTable('marcaciones')) {
            return;
        }

        try {
            Schema::table('marcaciones', function (Blueprint $table) {
                $table->dropIndex('marcaciones_doc_fecha_index');
            });
        } catch (\Throwable) {
        }

        if (Schema::hasColumn('marcaciones', 'sincronizado_at')) {
            Schema::table('marcaciones', function (Blueprint $table) {
                $table->dropIndex('marcaciones_sincronizado_at_index');
                $table->dropColumn('sincronizado_at');
            });
        }
    }
};
