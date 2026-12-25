<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (in_array(DB::connection()->getDriverName(), ['pgsql', 'sqlite'], true) === false) {
            throw new RuntimeException('RAVEN23 account-state sync supports PostgreSQL and SQLite only.');
        }
        if (Schema::hasTable('users') === false) {
            throw new RuntimeException('The account table must exist before account-state sync.');
        }
        if (Schema::hasTable('user_account_state_documents') === false) {
            Schema::create('user_account_state_documents', static function (Blueprint $table): void {
                $table->id();
                $table->foreignId('user_id')->constrained('users')->cascadeOnDelete();
                $table->string('collection', 40);
                $table->unsignedBigInteger('revision')->default(0);
                $table->json('payload');
                $table->unsignedBigInteger('updated_at_utc')->default(0);
                $table->timestamps();
                $table->unique(['user_id', 'collection'], 'user_account_state_owner_collection_unique');
                $table->index(['user_id', 'updated_at_utc']);
            });
        }
        if (Schema::hasTable('user_account_state_operations') === false) {
            Schema::create('user_account_state_operations', static function (Blueprint $table): void {
                $table->id();
                $table->foreignId('user_id')->constrained('users')->cascadeOnDelete();
                $table->string('collection', 40);
                $table->uuid('operation_id');
                $table->string('payload_hash', 64);
                $table->unsignedBigInteger('revision');
                $table->timestamp('created_at');
                $table->unique(['user_id', 'collection', 'operation_id'], 'user_account_state_operations_identity_unique');
                $table->index(['user_id', 'collection', 'created_at']);
            });
        }
        $this->assertColumns('user_account_state_documents', ['id', 'user_id', 'collection', 'revision', 'payload', 'updated_at_utc', 'created_at', 'updated_at']);
        $this->assertColumns('user_account_state_operations', ['id', 'user_id', 'collection', 'operation_id', 'payload_hash', 'revision', 'created_at']);
        $this->assertOwnerForeignKey('user_account_state_documents');
        $this->assertOwnerForeignKey('user_account_state_operations');
        $this->assertUnique('user_account_state_documents', ['user_id', 'collection']);
        $this->assertUnique('user_account_state_operations', ['user_id', 'collection', 'operation_id']);
    }

    private function assertColumns(string $table, array $required): void
    {
        $missing = array_values(array_diff($required, Schema::getColumnListing($table)));
        if ($missing !== []) throw new RuntimeException(sprintf('Existing %s is missing columns: %s', $table, implode(', ', $missing)));
    }

    private function assertUnique(string $table, array $columns): void
    {
        $found = collect(Schema::getIndexes($table))->contains(static fn (array $index): bool => ($index['unique'] || $index['primary']) && $index['columns'] === $columns);
        if ($found === false) throw new RuntimeException("Existing {$table} is missing a required unique index.");
    }

    private function assertOwnerForeignKey(string $table): void
    {
        $found = collect(Schema::getForeignKeys($table))->contains(static fn (array $key): bool => $key['columns'] === ['user_id'] && $key['foreign_table'] === 'users' && $key['foreign_columns'] === ['id'] && strtolower((string) ($key['on_delete'] ?? '')) === 'cascade');
        if ($found === false) throw new RuntimeException("{$table}.user_id must cascade to users.id.");
    }

    public function down(): void
    {
        // Forward-only: account-owned state must not be destroyed by rollback.
    }
};
