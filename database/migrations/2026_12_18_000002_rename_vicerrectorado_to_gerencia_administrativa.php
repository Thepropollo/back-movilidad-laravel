<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/** Los viajes externos los aprueba la Gerencia Administrativa, no Vicerrectorado. */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('mobilization_requests', fn ($t) => $t->renameColumn('rectorate_approver_id', 'management_approver_id'));
        DB::statement('ALTER TABLE mobilization_requests RENAME CONSTRAINT mobilization_requests_rectorate_approver_id_foreign TO mobilization_requests_management_approver_id_foreign');

        DB::table('roles')->where('name', 'vicerrector')->update(['name' => 'gerencia_administrativa']);

        // Orden importante: primero lo más específico.
        $replacements = [
            'vicerrector@uleam' => 'gerencia@uleam',
            'vicerrector2@uleam' => 'gerencia2@uleam',
            'vicerrector3@uleam' => 'gerencia3@uleam',
            '/app/vicerrector' => '/app/gerencia-administrativa',
            'viaje_vicerrector' => 'viaje_gerencia',
            '_rectorado' => '_gerencia',
            'VICERRECTOR_' => 'GERENCIA_',
            'VICERRECTORADO' => 'GERENCIA ADMINISTRATIVA',
            'Vicerrectorado' => 'Gerencia Administrativa',
            'vicerrectorado' => 'Gerencia Administrativa',
            'Vicerrector' => 'Gerencia Administrativa',
            'en rectorado' => 'en Gerencia Administrativa',
            'de rectorado' => 'de Gerencia Administrativa',
            'vicerrector' => 'gerencia_administrativa',
        ];
        $columns = [
            'users' => ['email', 'job_title', 'last_name', 'faculty_institution'],
            'mobilization_requests' => ['status', 'travel_reason'],
            'request_status_histories' => ['from_status', 'to_status', 'action', 'observation'],
            'alerts' => ['audience_role', 'type', 'route', 'title', 'detail'],
            'permissions' => ['label', 'description'],
        ];

        foreach ($columns as $table => $names) {
            foreach ($names as $column) {
                if (! Schema::hasColumn($table, $column)) {
                    continue;
                }
                foreach ($replacements as $old => $new) {
                    DB::update(
                        "UPDATE {$table} SET {$column} = replace({$column}::text, ?, ?)".($column === 'detail' ? '::'.Schema::getColumnType($table, $column) : '')." WHERE strpos({$column}::text, ?) > 0",
                        [$old, $new, $old]
                    );
                }
            }
        }
    }

    public function down(): void
    {
        // Sin vuelta automática de los textos: restaurar desde un respaldo.
        throw new RuntimeException('Migración no reversible.');
    }
};
