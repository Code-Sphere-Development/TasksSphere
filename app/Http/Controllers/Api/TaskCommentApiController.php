<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\Task;
use App\Models\TaskComment;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;

class TaskCommentApiController extends Controller
{
    /** Aeltester zuerst, wie ein Verlauf. */
    public function index(Task $task): JsonResponse
    {
        $this->authorize('viewAny', [TaskComment::class, $task]);

        $comments = $task->comments()->with('author')->get();

        return response()->json($comments->map->toApiArray()->values());
    }

    public function store(Request $request, Task $task): JsonResponse
    {
        $this->authorize('create', [TaskComment::class, $task]);

        $validated = $request->validate([
            'body' => 'required|string|max:'.TaskComment::MAX_LENGTH,
        ]);

        $comment = $task->comments()->create([
            'user_id' => $request->user()->id,
            'body' => $validated['body'],
        ]);

        return response()->json($comment->load('author')->toApiArray(), 201);
    }

    public function destroy(Task $task, TaskComment $comment): Response
    {
        $this->authorize('delete', $comment);
        $comment->delete();

        return response()->noContent();
    }
}
