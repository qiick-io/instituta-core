<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/** Finds the retry of an open native create by its content, without reading the drafts it is compared with. */
return new class extends Migration
{
    /** Drafts can be large, so few are in memory at once. */
    private const int CHUNK = 50;

    public function up(): void
    {
        Schema::table('proposals', function (Blueprint $table): void {
            $table->char('replay_hash', 64)->nullable();
            $table->index(['api_key_id', 'replay_hash'], 'proposals_replay_index');
        });

        // Retries of drafts sent before the upgrade still find them.
        DB::table('proposals')->join('sources', 'sources.id', '=', 'proposals.source_id')->where('sources.provider', 'native')
            ->where('proposals.status', 'open')->where('proposals.action', 'create')->whereNotNull('proposals.api_key_id')->whereNull('proposals.batch_id')
            ->select(['proposals.id', 'proposals.title', 'proposals.path', 'proposals.area', 'proposals.frontmatter_changes', 'proposals.body'])
            ->chunkById(self::CHUNK, function ($proposals): void {
                foreach ($proposals as $proposal) {
                    $metadata = $proposal->frontmatter_changes === null ? null : json_decode($proposal->frontmatter_changes, true, flags: JSON_THROW_ON_ERROR);
                    if (is_array($metadata)) {
                        ksort($metadata);
                    }
                    $content = json_encode([$proposal->title, $proposal->path, $proposal->area, $metadata, $proposal->body], JSON_THROW_ON_ERROR);
                    DB::table('proposals')->where('id', $proposal->id)
                        ->update(['replay_hash' => hash_hmac('sha256', $content, (string) config('app.key'))]);
                }
            }, 'proposals.id', 'id');
    }

    public function down(): void
    {
        Schema::table('proposals', function (Blueprint $table): void {
            $table->dropIndex('proposals_replay_index');
            $table->dropColumn('replay_hash');
        });
    }
};
