<?php

function dashboardDrops($conn, $userId, $sent)
{
    $userJoin = $sent ? 'LEFT JOIN users u ON n.recipient_id = u.id' : 'INNER JOIN users u ON n.sender_id = u.id';
    $ownerColumn = $sent ? 'n.sender_id' : 'n.recipient_id';
    $usernameKey = $sent ? 'recipient_username' : 'sender_username';

    $stmt = mysqli_prepare($conn, "
        SELECT n.id, n.title, u.username,
               CASE WHEN n.status = 'active' AND n.expires_at IS NOT NULL AND n.expires_at <= NOW()
                    THEN 'expired' ELSE n.status END,
               n.expires_at, n.redeemed_at, n.created_at, a.original_name, a.file_size
        FROM notes n
        $userJoin
        LEFT JOIN attachments a ON a.note_id = n.id
        WHERE $ownerColumn = ?
        ORDER BY n.created_at DESC, n.id DESC
    ");
    mysqli_stmt_bind_param($stmt, 'i', $userId);
    mysqli_stmt_execute($stmt);
    $noteId = 0;
    $title = '';
    $username = null;
    $status = '';
    $expiresAt = null;
    $redeemedAt = null;
    $createdAt = '';
    $attachmentName = null;
    $attachmentSize = null;
    mysqli_stmt_bind_result($stmt, $noteId, $title, $username, $status, $expiresAt, $redeemedAt, $createdAt,
        $attachmentName, $attachmentSize);

    $drops = [];
    while (mysqli_stmt_fetch($stmt)) {
        $drops[] = [
            'id' => $noteId,
            'title' => $title,
            $usernameKey => $username,
            'status' => $status,
            'expires_at' => $expiresAt,
            'redeemed_at' => $redeemedAt,
            'created_at' => $createdAt,
            'attachment_name' => $attachmentName,
            'attachment_size' => $attachmentSize,
        ];
    }
    mysqli_stmt_close($stmt);
    return $drops;
}

function dashboardActivity($conn, $userId)
{
    $stmt = mysqli_prepare($conn, "
        SELECT l.id, l.note_id, n.title, l.event_type, COALESCE(u.username, 'Link Recipient'),
               l.details, l.created_at
        FROM access_logs l
        INNER JOIN notes n ON l.note_id = n.id
        LEFT JOIN users u ON l.actor_user_id = u.id
        WHERE n.sender_id = ? OR n.recipient_id = ?
        ORDER BY l.created_at DESC, l.id DESC
        LIMIT 15
    ");
    mysqli_stmt_bind_param($stmt, 'ii', $userId, $userId);
    mysqli_stmt_execute($stmt);
    $eventId = 0;
    $noteId = 0;
    $noteTitle = '';
    $eventType = '';
    $actorUsername = '';
    $details = '';
    $createdAt = '';
    mysqli_stmt_bind_result($stmt, $eventId, $noteId, $noteTitle, $eventType, $actorUsername, $details, $createdAt);

    $activity = [];
    while (mysqli_stmt_fetch($stmt)) {
        $activity[] = [
            'id' => $eventId,
            'note_id' => $noteId,
            'note_title' => $noteTitle,
            'event_type' => $eventType,
            'actor_username' => $actorUsername,
            'details' => $details,
            'created_at' => $createdAt,
        ];
    }
    mysqli_stmt_close($stmt);
    return $activity;
}
