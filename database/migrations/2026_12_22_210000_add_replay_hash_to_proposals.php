<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Query\Builder;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/** Finds the retry of an open native create by its content, without reading the drafts it is compared with. */
return new class extends Migration
{
    /** Drafts can be large, so few are in memory at once. */
    private const int CHUNK = 50;

    /** MySQL commits each step on its own, so a rerun continues where an interrupted one stopped. */
    public function up(): void
    {
        if (! Schema::hasColumn('proposals', 'replay_hash')) {
            Schema::table('proposals', function (Blueprint $table): void {
                $table->char('replay_hash', 64)->nullable();
            });
        }
        if (! Schema::hasIndex('proposals', 'proposals_replay_index')) {
            Schema::table('proposals', function (Blueprint $table): void {
                $table->index(['api_key_id', 'replay_hash'], 'proposals_replay_index');
            });
        }

        // Retries of drafts sent before the upgrade still find them. Sorting rows that carry the text would
        // read all of it for every batch, so pages of IDs come first and the text follows for one batch.
        $last = null;
        while (($ids = $this->waiting($last)->pluck('proposals.id'))->isNotEmpty()) {
            DB::transaction(function () use ($ids): void {
                $drafts = DB::table('proposals')->whereIn('id', $ids->all())->get(['id', 'title', 'path', 'area', 'frontmatter_changes', 'body']);
                foreach ($drafts as $draft) {
                    // A draft decided meanwhile keeps no hash.
                    DB::table('proposals')->where('id', $draft->id)->where('status', 'open')->update(['replay_hash' => $this->hash($draft)]);
                }
            });
            $last = $ids->last();
        }
    }

    public function down(): void
    {
        if (Schema::hasIndex('proposals', 'proposals_replay_index')) {
            Schema::table('proposals', function (Blueprint $table): void {
                $table->dropIndex('proposals_replay_index');
            });
        }
        if (Schema::hasColumn('proposals', 'replay_hash')) {
            Schema::table('proposals', function (Blueprint $table): void {
                $table->dropColumn('replay_hash');
            });
        }
    }

    /** The next batch of open native creates without a hash whose key can still send a retry. */
    private function waiting(?string $after): Builder
    {
        return DB::table('proposals')
            // Walk the primary key from the last ID. MySQL otherwise sorts every open draft again for each batch.
            ->when(in_array(DB::connection()->getDriverName(), ['mysql', 'mariadb'], true), fn (Builder $drafts) => $drafts->forceIndex('PRIMARY'))
            ->when($after !== null, fn (Builder $drafts) => $drafts->where('proposals.id', '>', $after))
            ->where('proposals.status', 'open')->where('proposals.action', 'create')->whereNull('proposals.batch_id')->whereNull('proposals.replay_hash')
            ->whereIn('proposals.source_id', DB::table('sources')->where('provider', 'native')->select('id'))
            ->whereIn('proposals.api_key_id', DB::table('api_keys')->whereNull('revoked_at')
                ->where(fn (Builder $expiry) => $expiry->whereNull('expires_at')->orWhere('expires_at', '>', now()))->select('id'))
            ->orderBy('proposals.id')->limit(self::CHUNK);
    }

    private function hash(stdClass $draft): string
    {
        $metadata = $draft->frontmatter_changes === null ? null : json_decode($draft->frontmatter_changes, true, flags: JSON_THROW_ON_ERROR);
        if (is_array($metadata)) {
            ksort($metadata);
        }

        return hash_hmac('sha256', json_encode([$draft->title, $draft->path, $draft->area, $metadata, $draft->body], JSON_THROW_ON_ERROR), (string) config('app.key'));
    }
};
