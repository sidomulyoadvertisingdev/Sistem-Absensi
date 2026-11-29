<?php

namespace App\Support;

use Illuminate\Support\Facades\Redis;

/**
 * Jembatan realtime SSE (Server-Sent Events).
 *
 * Publisher memasukkan event ke Redis list milik user target;
 * endpoint SSE (Chatify) mengonsumsi list tersebut via blpop.
 */
class Realtime
{
    public static function keyForUser(int $userId): string
    {
        return 'chatify:sse:user:'.$userId;
    }

    /**
     * Publish event ke satu atau lebih user.
     */
    public static function publishToUsers(array $userIds, string $event, array $data): void
    {
        foreach (array_unique(array_map('intval', array_filter($userIds))) as $userId) {
            $key = self::keyForUser($userId);
            $payload = json_encode([
                'event' => $event,
                'data' => $data,
            ], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);

            Redis::connection()->pipeline(function ($pipe) use ($key, $payload) {
                $pipe->lpush($key, $payload);
                $pipe->expire($key, 900);
            });
        }
    }

    public static function membersOfGroup(int $groupId, ?int $exceptUserId = null): array
    {
        $q = \Illuminate\Support\Facades\DB::table('ch_group_user')
            ->where('group_id', $groupId);

        if ($exceptUserId !== null) {
            $q->where('user_id', '!=', $exceptUserId);
        }

        return $q->pluck('user_id')->map(fn ($id) => (int) $id)->all();
    }
}