<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * A message routed to several channels has one row per channel. They share a send id, so
 * Settings counts the message once (SeenEvents). The index that covers that count gets the
 * column too, and replaces the one without it.
 */
return new class extends Migration
{
    private const TABLE = 'ops_notify_logs';

    private const INDEX = 'ops_notify_logs_created_at_event_status_send_id_index';

    private const OLD_INDEX = 'ops_notify_logs_created_at_event_status_index';

    public function up(): void
    {
        if (! Schema::hasTable(self::TABLE)) {
            return;
        }

        if (! Schema::hasColumn(self::TABLE, 'send_id')) {
            Schema::table(self::TABLE, function (Blueprint $table) {
                // Null for a message with one destination, and for rows from before this column.
                $table->ulid('send_id')->nullable()->after('channel');
            });
        }

        // The new index first, so the count is covered by one of them at every moment.
        if (! Schema::hasIndex(self::TABLE, self::INDEX)) {
            Schema::table(self::TABLE, function (Blueprint $table) {
                $table->index(['created_at', 'event', 'status', 'send_id'], self::INDEX);
            });
        }

        if (Schema::hasIndex(self::TABLE, self::OLD_INDEX)) {
            Schema::table(self::TABLE, function (Blueprint $table) {
                $table->dropIndex(self::OLD_INDEX);
            });
        }
    }

    public function down(): void
    {
        if (! Schema::hasTable(self::TABLE)) {
            return;
        }

        if (! Schema::hasIndex(self::TABLE, self::OLD_INDEX)) {
            Schema::table(self::TABLE, function (Blueprint $table) {
                $table->index(['created_at', 'event', 'status'], self::OLD_INDEX);
            });
        }

        // Before the column: a column that is part of an index cannot be dropped.
        if (Schema::hasIndex(self::TABLE, self::INDEX)) {
            Schema::table(self::TABLE, function (Blueprint $table) {
                $table->dropIndex(self::INDEX);
            });
        }

        if (Schema::hasColumn(self::TABLE, 'send_id')) {
            Schema::table(self::TABLE, function (Blueprint $table) {
                $table->dropColumn('send_id');
            });
        }
    }
};
