<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/** Expands schemas installed by the older package pin without replacing grants or clients. */
return new class extends Migration
{
    public function getConnection(): ?string
    {
        return $this->connection ?? config('passport.connection');
    }

    public function up(): void
    {
        $columns = array_column(Schema::getColumns('oauth_grant_bindings'), 'name');

        Schema::table('oauth_grant_bindings', function (Blueprint $table) use ($columns): void {
            if (! in_array('updated_at', $columns, true)) {
                $table->dateTime('updated_at')->nullable();
            }

            if (! in_array('schema_version', $columns, true)) {
                $table->unsignedSmallInteger('schema_version')->default(1);
            }

            if (! in_array('metadata', $columns, true)) {
                $table->json('metadata')->nullable();
            }

            if (! in_array('revocation_reason', $columns, true)) {
                $table->string('revocation_reason', 32)->nullable();
            }
        });

        // SQLite already accepts the wider string. Keep its ownership trigger in place.
        if (Schema::getConnection()->getDriverName() !== 'sqlite') {
            Schema::table('oauth_client_metadata', function (Blueprint $table): void {
                $table->string('token_endpoint_auth_method', 128)->nullable()->change();
            });
        }
    }

    /** The previous application can run with these additive fields in place. */
    public function down(): void {}
};
