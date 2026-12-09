<?php

namespace App\Notifications;

use App\Models\TaskComment;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Notifications\Notification;
use Illuminate\Support\Str;
use NotificationChannels\Fcm\FcmChannel;
use NotificationChannels\Fcm\FcmMessage;
use NotificationChannels\Fcm\Resources\Notification as FcmNotification;

/**
 * Neuer Kommentar an einer Aufgabe, an der die Person beteiligt ist.
 * Aufbau wie TaskAssignedNotification.
 */
class TaskCommentedNotification extends Notification implements ShouldQueue
{
    use Queueable;

    public function __construct(protected TaskComment $comment) {}

    /**
     * @return array<int, string>
     */
    public function via(object $notifiable): array
    {
        if (! $notifiable->notify_push || empty($notifiable->routeNotificationForFcm())) {
            return [];
        }

        return [FcmChannel::class];
    }

    public function toFcm(object $notifiable): FcmMessage
    {
        $lang = $notifiable->language ?? 'de';
        $task = $this->comment->task;
        $prefix = $lang === 'en' ? 'New comment' : 'Neuer Kommentar';
        $author = $this->comment->author?->name ?? ($lang === 'en' ? 'Former account' : 'Ehemaliges Konto');

        return (new FcmMessage(notification: new FcmNotification(
            title: $prefix.': '.$task->title,
            body: $author.': '.Str::limit($this->comment->body, 100),
        )))
            ->data([
                'task_id' => (string) $task->id,
                'comment_id' => (string) $this->comment->id,
                'type' => 'commented',
            ]);
    }
}
