<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/*
| Additive and safe on a live MySQL 8 table:
| - two NULLABLE columns with no default value expression and no foreign key (ADD COLUMN is
|   ALGORITHM=INSTANT on MySQL 8.0.12+; no table copy, no long lock);
| - two secondary indexes (built online, ALGORITHM=INPLACE, LOCK=NONE).
| Existing rows keep NULL here until `php artisan payments:backfill-attribution` fills them in chunks.
| No existing column, value or money posting changes.
*/
return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasColumn('payments', 'branch_id')) {
            Schema::table('payments', function (Blueprint $table): void {
                // locations.id of the invoice the payment was allocated to (no FK on purpose: keeps the ALTER instant).
                $table->unsignedBigInteger('branch_id')->nullable();
            });
        }

        if (! Schema::hasColumn('payments', 'source')) {
            Schema::table('payments', function (Blueprint $table): void {
                $table->enum('source', ['office', 'field_app', 'pos_posting', 'installment_advance', 'historical', 'backfill'])->nullable();
            });
        }

        if (! $this->hasIndex('payments', 'payments_branch_id_payment_date_index')) {
            Schema::table('payments', fn (Blueprint $table) => $table->index(['branch_id', 'payment_date']));
        }

        if (! $this->hasIndex('payments', 'payments_source_index')) {
            Schema::table('payments', fn (Blueprint $table) => $table->index('source'));
        }
    }

    public function down(): void
    {
        if ($this->hasIndex('payments', 'payments_source_index')) {
            Schema::table('payments', fn (Blueprint $table) => $table->dropIndex('payments_source_index'));
        }
        if ($this->hasIndex('payments', 'payments_branch_id_payment_date_index')) {
            Schema::table('payments', fn (Blueprint $table) => $table->dropIndex('payments_branch_id_payment_date_index'));
        }
        if (Schema::hasColumn('payments', 'source')) {
            Schema::table('payments', fn (Blueprint $table) => $table->dropColumn('source'));
        }
        if (Schema::hasColumn('payments', 'branch_id')) {
            Schema::table('payments', fn (Blueprint $table) => $table->dropColumn('branch_id'));
        }
    }

    private function hasIndex(string $table, string $name): bool
    {
        return collect(Schema::getIndexes($table))->contains(fn (array $index) => $index['name'] === $name);
    }
};
