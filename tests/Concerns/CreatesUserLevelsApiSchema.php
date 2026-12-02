<?php

namespace Tests\Concerns;

use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

trait CreatesUserLevelsApiSchema
{
    use CreatesLevelsApiSchema;

    protected function setUpUserLevelsApiSchema(): void
    {
        $this->setUpLevelsApiSchema();
        $this->ensureUsersScoreColumn();
        $this->createLevelUserPivotTable();
        Schema::create('citizen_unseen_events', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('user_id');
            $table->string('event_type');
            $table->unsignedBigInteger('source_id');
            $table->dateTime('occurred_at', 6);
            $table->dateTime('seen_at', 6)->nullable();
            $table->json('payload');
            $table->unique(['user_id', 'event_type', 'source_id']);
        });
        Schema::create('wallets', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('user_id');
            foreach (['psc', 'blue', 'red', 'yellow', 'effect', 'satisfaction'] as $asset) {
                $table->decimal($asset, 20, 10)->default(0);
            }
            $table->timestamps();
        });
        Schema::create('recieved_level_prizes', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('user_id');
            $table->unsignedBigInteger('level_prize_id');
            $table->timestamps();
        });
        Schema::create('system_variables', function (Blueprint $table) {
            $table->string('name');
            $table->string('value');
        });
        Schema::create('wallet_mutation_operations', function (Blueprint $table) {
            $table->string('idempotency_key')->unique();
            $table->unsignedBigInteger('user_id');
            $table->string('asset');
            $table->string('direction');
            $table->decimal('amount', 20, 10);
        });
    }

    private function ensureUsersScoreColumn(): void
    {
        if (Schema::hasTable('users') && ! Schema::hasColumn('users', 'score')) {
            Schema::table('users', function (Blueprint $table) {
                $table->unsignedBigInteger('score')->default(0);
            });
        }
    }

    private function createLevelUserPivotTable(): void
    {
        if (Schema::hasTable('level_user')) {
            return;
        }

        Schema::create('level_user', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('user_id');
            $table->unsignedBigInteger('level_id');
            $table->timestamps();
        });
    }
}
