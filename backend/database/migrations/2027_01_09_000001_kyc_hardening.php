<?php

use App\Models\KycDocument;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/*
 * Endurecimiento de KYC:
 *  - document_number cifrado (pasa a text) + document_number_hash para detectar el mismo documento en varias cuentas.
 *  - files_purged_at: los archivos ya se borraron por retención (la fila queda como historial).
 *  - kyc_access_logs: quién abrió qué documento o exportó el CSV.
 *  - índices de la cola (status, created_at) y de lo resuelto hoy (status, reviewed_at).
 *  - las solicitudes "Reemplazado por nueva solicitud" pasan al estado superseded (no cuentan como rechazos).
 */
return new class extends Migration
{
    public function down() : void
    {
        Schema::dropIfExists('kyc_access_logs');

        Schema::table('kyc_documents', function(Blueprint $table) {
            foreach (['idx_kyc_status_created', 'idx_kyc_status_reviewed', 'idx_kyc_number_hash'] as $index) {
                if (Schema::hasIndex('kyc_documents', $index)) {
                    $table->dropIndex($index);
                }
            }
            $table->dropColumn(['document_number_hash', 'files_purged_at']);
        });
    }

    public function up() : void
    {
        Schema::table('kyc_documents', function(Blueprint $table) {
            $table->text('document_number')->nullable()->change();
            $table->string('document_number_hash', 64)->nullable()->after('document_number');
            $table->timestamp('files_purged_at')->nullable()->after('reviewed_at');
            $table->index(['status', 'created_at'], 'idx_kyc_status_created');
            $table->index(['status', 'reviewed_at'], 'idx_kyc_status_reviewed');
            $table->index('document_number_hash', 'idx_kyc_number_hash');
        });

        Schema::create('kyc_access_logs', function(Blueprint $table) {
            $table->id();
            $table->foreignSnowflake('kyc_document_id')->nullable()->constrained('kyc_documents')->cascadeOnDelete();
            $table->foreignSnowflake('user_id')->nullable()->constrained('users')->nullOnDelete();
            // view | front | back | selfie | export
            $table->string('action', 20);
            $table->string('ip_address', 45)->nullable();
            $table->timestamp('created_at')->useCurrent();

            $table->index(['kyc_document_id', 'created_at'], 'idx_kyc_access_document');
            $table->index('created_at', 'idx_kyc_access_created');
        });

        // Datos existentes: reemplazados → superseded; números en claro → cifrados + huella.
        DB::table('kyc_documents')
            ->where('status', KycDocument::STATUS_REJECTED)
            ->where('rejection_reason', 'Reemplazado por nueva solicitud')
            ->update(['status' => KycDocument::STATUS_SUPERSEDED]);

        DB::table('kyc_documents')->whereNotNull('document_number')->whereNull('document_number_hash')
            ->orderBy('id')->chunkById(500, function($rows) {
                foreach ($rows as $row) {
                    DB::table('kyc_documents')->where('id', $row->id)->update([
                        'document_number_hash' => KycDocument::numberHash((string) $row->document_type, (string) $row->document_number),
                        'document_number' => Crypt::encryptString((string) $row->document_number),
                    ]);
                }
            });
    }
};
