<?php

namespace App\Observers;

use App\Models\TaskComment;
use App\Notifications\TaskCommentedNotification;
use Illuminate\Support\Facades\Log;

/**
 * Eine Stelle fuer Weboberflaeche und API: Wer an der Aufgabe beteiligt ist,
 * erfaehrt von einem neuen Kommentar - ausser dem Autor selbst.
 */
class TaskCommentObserver
{
    public function created(TaskComment $comment): void
    {
        $task = $comment->task;

        $recipients = collect([$task->user, $task->assignedTo])
            ->filter()
            ->unique('id')
            ->reject(fn ($user) => $user->id === $comment->user_id);

        foreach ($recipients as $recipient) {
            // Der Kommentar steht bereits; ein Fehler beim Einreihen darf
            // das Speichern nicht nachtraeglich scheitern lassen.
            try {
                $recipient->notify(new TaskCommentedNotification($comment));
            } catch (\Throwable $e) {
                Log::error('Hinweis auf Kommentar '.$comment->id.' konnte nicht eingereiht werden: '.$e->getMessage(), [
                    'task_id' => $task->id,
                    'comment_id' => $comment->id,
                    'user_id' => $recipient->id,
                    'exception' => $e,
                ]);
            }
        }
    }
}
