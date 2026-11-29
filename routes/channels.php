<?php

use App\Models\ChatRoom;
use Illuminate\Support\Facades\Broadcast;

Broadcast::channel('job-todo.{userId}', function ($user, $userId) {
    if (! $user) {
        return false;
    }

    return (int) $user->id === (int) $userId;
});

Broadcast::channel('chat.room.{roomId}', function ($user, $roomId) {
    return ChatRoom::where('id', $roomId)
        ->whereHas('members', fn ($q) => $q->where('users.id', $user->id))
        ->exists();
});

Broadcast::channel('chat.user.{userId}', function ($user, $userId) {
    return (int) $user->id === (int) $userId;
});

Broadcast::channel('chatify.user.{userId}', function ($user, $userId) {
    return (int) $user->id === (int) $userId;
});

Broadcast::channel('chatify.group.{groupId}', function ($user, $groupId) {
    return \Illuminate\Support\Facades\DB::table('ch_group_user')
        ->where('group_id', $groupId)
        ->where('user_id', $user->id)
        ->exists();
});

// Channel realtime aplikasi mobile (Echo Laravel .private() -> prefix 'private-')
Broadcast::channel('private-chatify.user.{userId}', function ($user, $userId) {
    if (! $user) {
        return false;
    }

    return (int) $user->id === (int) $userId;
});

Broadcast::channel('private-chatify.group.{groupId}', function ($user, $groupId) {
    if (! $user) {
        return false;
    }

    return \Illuminate\Support\Facades\DB::table('ch_group_user')
        ->where('group_id', $groupId)
        ->where('user_id', $user->id)
        ->exists();
});

Broadcast::channel('chatify.presence', function ($user) {
    return [
        'id' => (int) $user->id,
        'name' => $user->name,
    ];
});
