<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * A message routed to several channels has one row per channel. They share a send id, so
 * Settings counts the message once (SeenEvents). The index that covers that count gets the
 * column too, and replaces the one without it.
 *
 * The event leads the new index: the count groups by event and counts distinct send ids, and
 * MySQL and MariaDB do both in one pass over an index in that order. With created_at first
 * they sort the rows and read each one from the table (15 to 20 times slower, measured on
 * MariaDB 10.11). The single-column created_at index stays for pruning and sorting by date.
 *
 * Each change is a statement of its own: on current MySQL and MariaDB the column is added
 * instantly and the index is built without blocking writes, while one combined ALTER rebuilds
 * the table.
 */
return new class extends Migration
{
    private const TABLE = 'ops_notify_logs';

    private const INDEX = 'ops_notify_logs_event_created_at_status_send_id_index';

    private const OLD_INDEX = 'ops_notify_logs_created_at_event_status_index';

    public function up(): void
    {
        if (! Schema::hasTable(self::TABLE)) {
            return;
        }

        if (! Schema::hasColumn(self::TABLE, 'send_id')) {
            Schema::table(self::TABLE, function (Blueprint $table) {
                // Null for a message with one destination, and for rows from before this column.
                // Appended as the last column: MySQL 8.0.12 to 8.0.28 adds a column instantly
                // only there, and nothing reads the columns by position.
                $column = $table->ulid('send_id')->nullable();

                // A ULID is ASCII. One byte per character and a binary comparison halve the
                // time of the distinct count (MariaDB 10.11, 3M rows). Set now: changing it
                // later copies the table. Other databases do not know these names.
                if (in_array(Schema::getConnection()->getDriverName(), ['mysql', 'mariadb'], true)) {
                    $column->charset('ascii')->collation('ascii_bin');
                }
            });
        }

        // The new index first, so the count is covered by one of them at every moment.
        if (! Schema::hasIndex(self::TABLE, self::INDEX)) {
            Schema::table(self::TABLE, function (Blueprint $table) {
                $table->index(['event', 'created_at', 'status', 'send_id'], self::INDEX);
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
