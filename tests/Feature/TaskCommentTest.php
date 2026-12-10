<?php

use App\Livewire\TaskComments;
use App\Livewire\TaskManager;
use App\Models\Task;
use App\Models\TaskComment;
use App\Models\User;
use App\Models\UserDevice;
use App\Notifications\TaskCommentedNotification;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Notification;
use Laravel\Sanctum\Sanctum;
use Livewire\Livewire;

uses(RefreshDatabase::class);

beforeEach(fn () => Notification::fake());

/** Ohne Geraet liefert via() keinen Kanal, und der Fake zeichnet nichts auf. */
function commentRecipient(): User
{
    $user = User::factory()->create(['notify_push' => true]);
    UserDevice::factory()->create(['user_id' => $user->id]);

    return $user;
}

// --- API ---------------------------------------------------------------

test('the owner can post and list comments via the api, oldest first', function () {
    $owner = User::factory()->create();
    $task = Task::factory()->for($owner)->create();
    Sanctum::actingAs($owner);

    $this->postJson("/api/tasks/{$task->id}/comments", ['body' => 'Erster'])
        ->assertCreated()
        ->assertJsonPath('body', 'Erster')
        ->assertJsonPath('author.id', $owner->id);

    $this->travel(1)->minutes();
    $this->postJson("/api/tasks/{$task->id}/comments", ['body' => 'Zweiter'])->assertCreated();

    $this->getJson("/api/tasks/{$task->id}/comments")
        ->assertOk()
        ->assertJsonCount(2)
        ->assertJsonPath('0.body', 'Erster')
        ->assertJsonPath('1.body', 'Zweiter');
});

test('the responsible person can comment on a task they do not own', function () {
    $owner = User::factory()->create();
    $responsible = User::factory()->create();
    $task = Task::factory()->for($owner)->create(['assigned_to' => $responsible->id]);
    Sanctum::actingAs($responsible);

    $this->postJson("/api/tasks/{$task->id}/comments", ['body' => 'Erledige ich morgen'])->assertCreated();
});

test('strangers can neither read nor write comments', function () {
    $task = Task::factory()->for(User::factory())->create();
    TaskComment::factory()->for($task)->create();
    Sanctum::actingAs(User::factory()->create());

    $this->getJson("/api/tasks/{$task->id}/comments")->assertForbidden();
    $this->postJson("/api/tasks/{$task->id}/comments", ['body' => 'Hallo'])->assertForbidden();
    expect(TaskComment::count())->toBe(1);
});

test('the body is required and limited in length', function () {
    $owner = User::factory()->create();
    $task = Task::factory()->for($owner)->create();
    Sanctum::actingAs($owner);

    $this->postJson("/api/tasks/{$task->id}/comments", ['body' => ''])->assertJsonValidationErrors('body');
    $this->postJson("/api/tasks/{$task->id}/comments", ['body' => str_repeat('a', TaskComment::MAX_LENGTH + 1)])
        ->assertJsonValidationErrors('body');
});

test('only the author can delete a comment', function () {
    $owner = User::factory()->create();
    $responsible = User::factory()->create();
    $task = Task::factory()->for($owner)->create(['assigned_to' => $responsible->id]);
    $comment = TaskComment::factory()->for($task)->create(['user_id' => $responsible->id]);

    Sanctum::actingAs($owner);
    $this->deleteJson("/api/tasks/{$task->id}/comments/{$comment->id}")->assertForbidden();

    Sanctum::actingAs($responsible);
    $this->deleteJson("/api/tasks/{$task->id}/comments/{$comment->id}")->assertNoContent();
    expect(TaskComment::count())->toBe(0);
});

test('a comment cannot be deleted through another task', function () {
    $owner = User::factory()->create();
    $task = Task::factory()->for($owner)->create();
    $other = Task::factory()->for($owner)->create();
    $comment = TaskComment::factory()->for($other)->create(['user_id' => $owner->id]);
    Sanctum::actingAs($owner);

    $this->deleteJson("/api/tasks/{$task->id}/comments/{$comment->id}")->assertNotFound();
});

test('comments of a deleted account stay with a null author', function () {
    $owner = User::factory()->create();
    $former = User::factory()->create();
    $task = Task::factory()->for($owner)->create();
    TaskComment::factory()->for($task)->create(['user_id' => $former->id, 'body' => 'Bleibt']);
    $former->delete();
    Sanctum::actingAs($owner);

    $this->getJson("/api/tasks/{$task->id}/comments")
        ->assertJsonPath('0.body', 'Bleibt')
        ->assertJsonPath('0.author', null);
});

// --- Benachrichtigung ----------------------------------------------------

test('a comment notifies the other participants but not the author', function () {
    $owner = commentRecipient();
    $responsible = commentRecipient();
    $task = Task::factory()->for($owner)->create(['assigned_to' => $responsible->id]);
    Notification::fake();
    Sanctum::actingAs($responsible);

    $this->postJson("/api/tasks/{$task->id}/comments", ['body' => 'Fertig?'])->assertCreated();

    Notification::assertSentToTimes($owner, TaskCommentedNotification::class, 1);
    Notification::assertNotSentTo($responsible, TaskCommentedNotification::class);
});

test('a note on your own unassigned task sends nothing', function () {
    $owner = commentRecipient();
    $task = Task::factory()->for($owner)->create();
    Sanctum::actingAs($owner);

    $this->postJson("/api/tasks/{$task->id}/comments", ['body' => 'Notiz an mich'])->assertCreated();

    Notification::assertNothingSent();
});

test('the push names the task, the author and an excerpt', function () {
    $owner = User::factory()->create(['language' => 'de']);
    $author = User::factory()->create(['first_name' => 'Ada', 'last_name' => 'Lovelace']);
    $task = Task::factory()->for($owner)->create(['title' => 'Muell']);
    $comment = TaskComment::factory()->for($task)->create(['user_id' => $author->id, 'body' => str_repeat('x', 150)]);

    $message = (new TaskCommentedNotification($comment))->toFcm($owner)->toArray();

    expect($message['notification']['title'])->toBe('Neuer Kommentar: Muell')
        ->and($message['notification']['body'])->toStartWith('Ada Lovelace: ')
        ->and(mb_strlen($message['notification']['body']))->toBeLessThan(130)
        ->and($message['data'])->toMatchArray(['task_id' => (string) $task->id, 'type' => 'commented']);
});

// --- Weboberflaeche -------------------------------------------------------

test('the task detail shows the comments', function () {
    $owner = User::factory()->create();
    $task = Task::factory()->for($owner)->create(['recurrence_rule' => null, 'is_archived' => false]);
    TaskComment::factory()->for($task)->create(['user_id' => $owner->id, 'body' => 'Sichtbarer Kommentar']);

    Livewire::actingAs($owner)
        ->test(TaskManager::class)
        ->call('showTaskDetail', $task->id)
        ->assertSeeLivewire(TaskComments::class);

    Livewire::actingAs($owner)
        ->test(TaskComments::class, ['taskId' => $task->id])
        ->assertSee('Sichtbarer Kommentar');
});

test('a comment can be added and deleted in the web ui', function () {
    $owner = User::factory()->create();
    $task = Task::factory()->for($owner)->create();

    $component = Livewire::actingAs($owner)
        ->test(TaskComments::class, ['taskId' => $task->id])
        ->set('body', '  Neue Notiz  ')
        ->call('addComment')
        ->assertHasNoErrors()
        ->assertSet('body', '')
        ->assertSee('Neue Notiz');

    $comment = TaskComment::sole();
    expect($comment->body)->toBe('Neue Notiz')->and($comment->user_id)->toBe($owner->id);

    $component->call('deleteComment', $comment->id)->assertDontSee('Neue Notiz');
    expect(TaskComment::count())->toBe(0);
});

test('an empty comment is rejected in the web ui', function () {
    $owner = User::factory()->create();
    $task = Task::factory()->for($owner)->create();

    Livewire::actingAs($owner)
        ->test(TaskComments::class, ['taskId' => $task->id])
        ->set('body', '   ')
        ->call('addComment')
        ->assertHasErrors(['body' => 'required']);
});

test('strangers cannot open the comments of a task', function () {
    $task = Task::factory()->for(User::factory())->create();

    Livewire::actingAs(User::factory()->create())
        ->test(TaskComments::class, ['taskId' => $task->id])
        ->assertForbidden();
});

test('the push follows the language of the recipient', function () {
    $owner = User::factory()->create(['language' => 'en']);
    $task = Task::factory()->for($owner)->create(['title' => 'Trash']);
    $comment = TaskComment::factory()->for($task)->create(['user_id' => null]);

    $message = (new TaskCommentedNotification($comment))->toFcm($owner)->toArray();

    expect($message['notification']['title'])->toBe('New comment: Trash')
        ->and($message['notification']['body'])->toStartWith('Former account: ');
});
