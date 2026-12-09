<?php

namespace App\Policies;

use App\Models\Task;
use App\Models\TaskComment;
use App\Models\User;

/**
 * Kommentieren darf, wer die Aufgabe sehen darf - dieselbe Grenze wie
 * TaskPolicy::view, damit Kommentare nichts preisgeben, was die Aufgabe
 * selbst nicht zeigt.
 */
class TaskCommentPolicy
{
    public function __construct(private readonly TaskPolicy $tasks) {}

    public function viewAny(User $user, Task $task): bool
    {
        return $this->tasks->view($user, $task);
    }

    public function create(User $user, Task $task): bool
    {
        return $this->tasks->view($user, $task);
    }

    /** Nur die eigenen, und nur solange man die Aufgabe noch sieht. */
    public function delete(User $user, TaskComment $comment): bool
    {
        return $comment->user_id === $user->id
            && $this->tasks->view($user, $comment->task);
    }
}
