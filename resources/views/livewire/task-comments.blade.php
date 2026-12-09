{{-- Kommentarverlauf einer Aufgabe, aeltester zuerst. --}}
<section class="mt-8 border-t border-gray-100 dark:border-gray-700 pt-6" aria-labelledby="task-comments-title">
    <h4 id="task-comments-title" class="text-sm font-semibold text-gray-500 dark:text-gray-400">
        {{ __('Comments') }}
        @if($comments->isNotEmpty())
            <span class="tabular-nums">({{ $comments->count() }})</span>
        @endif
    </h4>

    @if($comments->isEmpty())
        <p class="mt-3 text-sm text-gray-400 dark:text-gray-500">{{ __('No comments yet.') }}</p>
    @else
        <ul class="mt-3 space-y-3">
            @foreach($comments as $comment)
                <li wire:key="task-comment-{{ $comment->id }}" class="rounded-xl bg-gray-50 dark:bg-gray-700/50 px-4 py-3">
                    <div class="flex items-baseline justify-between gap-3">
                        <span class="text-sm font-semibold text-gray-900 dark:text-white break-words">
                            {{ $comment->author?->name ?? __('Former account') }}
                        </span>
                        <div class="flex items-center gap-2 flex-shrink-0">
                            <time datetime="{{ $comment->created_at->toIso8601String() }}" title="{{ $comment->created_at->isoFormat('L LT') }}" class="text-xs text-gray-400 dark:text-gray-500">
                                {{ $comment->created_at->diffForHumans() }}
                            </time>
                            @can('delete', $comment)
                                <button type="button"
                                        wire:click="deleteComment({{ $comment->id }})"
                                        wire:confirm="{{ __('Delete this comment?') }}"
                                        aria-label="{{ __('Delete comment') }}"
                                        class="p-1 text-gray-400 hover:text-red-600 dark:hover:text-red-400 rounded transition-colors">
                                    <svg class="h-4 w-4" fill="none" stroke="currentColor" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M6 18L18 6M6 6l12 12"/></svg>
                                </button>
                            @endcan
                        </div>
                    </div>
                    <p class="mt-1 text-sm text-gray-700 dark:text-gray-300 whitespace-pre-line break-words">{{ $comment->body }}</p>
                </li>
            @endforeach
        </ul>
    @endif

    <form wire:submit="addComment" class="mt-4">
        <label for="task-comment-body" class="sr-only">{{ __('Write a comment') }}</label>
        <textarea id="task-comment-body"
                  wire:model="body"
                  rows="2"
                  maxlength="{{ \App\Models\TaskComment::MAX_LENGTH }}"
                  placeholder="{{ __('Write a comment…') }}"
                  class="block w-full rounded-xl border-gray-300 dark:border-gray-600 dark:bg-gray-900 dark:text-gray-200 text-sm focus:border-brand-500 focus:ring-brand-500"></textarea>
        @error('body')
            <p class="mt-1 text-sm text-red-600 dark:text-red-400">{{ $message }}</p>
        @enderror
        <div class="mt-2 flex justify-end">
            <button type="submit" wire:loading.attr="disabled" class="inline-flex items-center px-4 py-2 text-sm font-bold rounded-xl text-white bg-brand-600 hover:bg-brand-700 disabled:opacity-50 transition-all">
                {{ __('Comment') }}
            </button>
        </div>
    </form>
</section>
