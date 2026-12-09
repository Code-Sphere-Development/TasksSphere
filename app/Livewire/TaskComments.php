<?php

namespace App\Livewire;

use App\Models\Task;
use App\Models\TaskComment;
use Illuminate\Contracts\View\View;
use Illuminate\Support\Facades\Auth;
use Livewire\Attributes\Locked;
use Livewire\Component;

/**
 * Kommentarverlauf im Detail-Modal einer Aufgabe. Eigene Komponente, damit
 * der ohnehin grosse TaskManager nicht weiter waechst.
 */
class TaskComments extends Component
{
    #[Locked]
    public int $taskId;

    public string $body = '';

    public function mount(int $taskId): void
    {
        $this->taskId = $taskId;
        $this->authorize('viewAny', [TaskComment::class, $this->task()]);
    }

    public function addComment(): void
    {
        $task = $this->task();
        $this->authorize('create', [TaskComment::class, $task]);

        $this->body = trim($this->body);
        $validated = $this->validate([
            'body' => 'required|string|max:'.TaskComment::MAX_LENGTH,
        ]);

        $task->comments()->create([
            'user_id' => Auth::id(),
            'body' => $validated['body'],
        ]);

        $this->reset('body');
    }

    public function deleteComment(int $commentId): void
    {
        $comment = $this->task()->comments()->findOrFail($commentId);
        $this->authorize('delete', $comment);
        $comment->delete();
    }

    public function render(): View
    {
        return view('livewire.task-comments', [
            'comments' => $this->task()->comments()->with('author')->get(),
        ]);
    }

    private function task(): Task
    {
        return Task::findOrFail($this->taskId);
    }
}
