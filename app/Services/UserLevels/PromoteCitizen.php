<?php

namespace App\Services\UserLevels;

use App\Models\Level\Level;
use App\Models\User;
use Illuminate\Support\Facades\DB;

class PromoteCitizen
{
    public function promote(int $userId, int $scoreIncrease): User
    {
        $user = DB::transaction(function () use ($userId, $scoreIncrease): User {
            $user = User::query()->lockForUpdate()->findOrFail($userId);
            $user->score = (int) ($user->score ?? 0) + $scoreIncrease;
            $user->save();

            $this->attachQualifyingLevels($user);

            return $user;
        });

        return $user->refresh()->load('levels');
    }

    private function attachQualifyingLevels(User $user): void
    {
        $previousLevel = $user->levels->sortByDesc(fn (Level $level) => $level->numeric_score)->first();
        $qualifyingLevels = Level::query()
            ->whereNumericScore('<=', (int) $user->score)
            ->orderByNumericScore()
            ->orderBy('id')
            ->with(['prize' => fn ($query) => $query->orderBy('id')])
            ->get();
        $occurredAt = now('UTC')->format('Y-m-d H:i:s.u');
        $events = [];

        foreach ($qualifyingLevels as $level) {
            if ($previousLevel && $level->numeric_score <= $previousLevel->numeric_score) {
                continue;
            }

            $events[] = [
                'user_id' => $user->id,
                'event_type' => 'level_up',
                'source_id' => $level->id,
                'occurred_at' => $occurredAt,
                'payload' => json_encode([
                    'previous_level' => $previousLevel ? ['id' => $previousLevel->id, 'name' => $previousLevel->name] : null,
                    'new_level' => ['id' => $level->id, 'name' => $level->name],
                    'reward' => $this->awardPrize($user->id, $level),
                ], JSON_THROW_ON_ERROR),
            ];
            $previousLevel = $level;
        }

        if ($events !== []) {
            $user->levels()->attach(array_column($events, 'source_id'));
            DB::table('citizen_unseen_events')->upsert($events, ['user_id', 'event_type', 'source_id'], ['source_id']);
        }
    }

    private function awardPrize(int $userId, Level $level): ?array
    {
        $prize = $level->prize;
        if (! $prize || DB::table('recieved_level_prizes')
            ->where('user_id', $userId)->where('level_prize_id', $prize->id)->exists()) {
            return null;
        }

        $rate = (float) DB::table('system_variables')->where('name', 'psc')->value('value');
        $rate = is_finite($rate) && $rate > 0 ? $rate : 30000;
        $reward = [
            'psc' => $this->formatRewardAmount((float) $prize->psc / $rate),
            'blue' => (string) $prize->blue,
            'red' => (string) $prize->red,
            'yellow' => (string) $prize->yellow,
            'effect' => (string) $prize->effect,
            'satisfaction' => $this->formatRewardAmount((float) $prize->satisfaction),
        ];

        $credits = [];
        foreach ($reward as $asset => $amount) {
            if ($amount === '0') {
                continue;
            }
            // Use the same key as levels-service so an interrupted promotion can resume safely.
            $key = "level-prize:{$userId}:{$prize->id}:{$asset}";
            $existing = DB::table('wallet_mutation_operations')->where('idempotency_key', $key)->lockForUpdate()->first();
            if ($existing) {
                $recordedAmount = (string) $existing->amount;
                if (str_contains($recordedAmount, '.')) {
                    $recordedAmount = rtrim(rtrim($recordedAmount, '0'), '.');
                }
                if ((int) $existing->user_id !== $userId || $existing->asset !== $asset
                    || $existing->direction !== 'credit'
                    || $recordedAmount !== $amount) {
                    throw new \RuntimeException('Level prize conflicts with an existing wallet credit.');
                }
                continue;
            }
            DB::table('wallet_mutation_operations')->insert([
                'idempotency_key' => $key,
                'user_id' => $userId,
                'asset' => $asset,
                'direction' => 'credit',
                'amount' => $amount,
            ]);
            $credits[$asset] = $amount;
        }

        $now = now();
        if ($credits !== [] && DB::table('wallets')->where('user_id', $userId)
            ->incrementEach($credits, ['updated_at' => $now]) !== 1) {
            throw new \RuntimeException('Expected one wallet for the level prize recipient.');
        }
        DB::table('recieved_level_prizes')->insert([
            'user_id' => $userId,
            'level_prize_id' => $prize->id,
            'created_at' => $now,
            'updated_at' => $now,
        ]);

        return $reward;
    }

    private function formatRewardAmount(float $amount): string
    {
        if (! is_finite($amount) || $amount < 0) {
            throw new \RuntimeException('Invalid level prize amount.');
        }

        return rtrim(rtrim(number_format($amount, 2, '.', ''), '0'), '.');
    }
}
