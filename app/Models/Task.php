<?php

namespace App\Models;

use App\Enums\TaskPriority;
use App\Enums\TaskRotation;
use App\Enums\TaskSource;
use App\Observers\TaskObserver;
use Database\Factories\TaskFactory;
use Illuminate\Database\Eloquent\Attributes\ObservedBy;
use Illuminate\Database\Eloquent\Casts\Attribute;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\SoftDeletes;
use Illuminate\Support\Arr;
use Illuminate\Support\Carbon;

#[ObservedBy(TaskObserver::class)]
class Task extends Model
{
    /** @use HasFactory<TaskFactory> */
    use HasFactory, SoftDeletes;

    protected $fillable = [
        'user_id',
        'assigned_to',
        'rotation_strategy',
        'task_list_id',
        'title',
        'description',
        'priority',
        'due_at',
        'completed_at',
        'is_active',
        'is_archived',
        'recurrence_rule',
        'recurrence_timezone',
        'last_notified_at',
        'source',
        'external_id',
    ];

    protected $casts = [
        'due_at' => 'datetime',
        'completed_at' => 'datetime',
        'last_notified_at' => 'datetime',
        'is_active' => 'boolean',
        'is_archived' => 'boolean',
        'recurrence_rule' => 'array',
        'source' => TaskSource::class,
        'priority' => TaskPriority::class,
        'rotation_strategy' => TaskRotation::class,
    ];

    public function user()
    {
        return $this->belongsTo(User::class);
    }

    public function completions()
    {
        return $this->hasMany(TaskCompletion::class);
    }

    /** Aeltester zuerst, wie ein Verlauf; id als Gleichstand-Brecher. */
    public function comments()
    {
        return $this->hasMany(TaskComment::class)->orderBy('created_at')->orderBy('id');
    }

    /** Der Kreis moeglicher Zustaendiger. */
    public function assignees()
    {
        return $this->belongsToMany(User::class, 'task_assignments')
            ->withPivot('assigned_by')
            ->withTimestamps();
    }

    /** Die aktuell zustaendige Person. */
    public function assignedTo()
    {
        return $this->belongsTo(User::class, 'assigned_to');
    }

    /**
     * Nimmt die Person in den Kreis auf und macht sie zustaendig.
     */
    public function assignTo(User $user, ?User $by = null): void
    {
        $this->assignees()->syncWithoutDetaching([$user->id => ['assigned_by' => $by?->id]]);
        $this->assigned_to = $user->id;
        $this->save();
    }

    public function removeAssignee(User $user): void
    {
        $this->assignees()->detach($user->id);

        if ($this->assigned_to === $user->id) {
            $this->assigned_to = null;
            $this->save();
        }
    }

    /**
     * Aufgaben, die der Person gehoeren oder ihr zugewiesen sind.
     *
     * Bewusst getrennt von der Relation user()->tasks(): Das Dashboard nutzt
     * diesen Blick, GET /api/tasks behaelt seine bisherige Bedeutung, weil der
     * Gehirn-Agent daran haengt.
     */
    public function scopeForPerson($query, int $userId)
    {
        return $query->where(function ($q) use ($userId) {
            $q->where('user_id', $userId)->orWhere('assigned_to', $userId);
        });
    }

    public function taskList()
    {
        return $this->belongsTo(TaskList::class);
    }

    protected function serializeDate(\DateTimeInterface $date)
    {
        return $date->format('Y-m-d H:i:s');
    }

    /**
     * Accessor for due_at to return in local timezone.
     */
    protected function dueAt(): Attribute
    {
        return Attribute::make(
            get: function ($value) {
                if (! $value) {
                    return null;
                }
                $date = Carbon::parse($value);
                if ($this->recurrence_timezone) {
                    $date->setTimezone($this->recurrence_timezone);
                }

                return $date;
            }
        )->withoutObjectCaching();
    }

    /**
     * Accessor for completed_at to return in local timezone.
     */
    protected function completedAt(): Attribute
    {
        return Attribute::make(
            get: function ($value) {
                if (! $value) {
                    return null;
                }
                $date = Carbon::parse($value);
                if ($this->recurrence_timezone) {
                    $date->setTimezone($this->recurrence_timezone);
                }

                return $date;
            }
        )->withoutObjectCaching();
    }

    /**
     * Accessor for last_notified_at to return in local timezone.
     */
    protected function lastNotifiedAt(): Attribute
    {
        return Attribute::make(
            get: function ($value) {
                if (! $value) {
                    return null;
                }
                $date = Carbon::parse($value);
                if ($this->recurrence_timezone) {
                    $date->setTimezone($this->recurrence_timezone);
                }

                return $date;
            }
        )->withoutObjectCaching();
    }

    public function isRecurring(): bool
    {
        return ! empty($this->recurrence_rule);
    }

    /**
     * Ausgeschriebene Wiederholungsregel fuer die Anzeige, null wenn einmalig.
     */
    public function recurrenceSummary(): ?string
    {
        if (! $this->isRecurring()) {
            return null;
        }

        $rule = $this->recurrence_rule;
        $frequency = $rule['frequency'] ?? null;

        $label = $this->frequencyLabel($frequency, (int) ($rule['interval'] ?? 1));

        if ($label === null) {
            return null;
        }

        $parts = [$label];

        if ($frequency === 'weekly' && ! empty($rule['weekdays'])) {
            $parts[] = $this->weekdayList($rule['weekdays']);
        }

        if (! empty($rule['times'])) {
            $parts[] = __('at :times', ['times' => $this->joinList($rule['times'])]);
        }

        $summary = implode(', ', $parts);

        if ($this->recurrence_timezone) {
            $summary .= ' ('.$this->recurrence_timezone.')';
        }

        return $summary;
    }

    /**
     * Bestimmt nach einer Erledigung die naechste zustaendige Person.
     *
     * Nur fuer wiederkehrende Aufgaben sinnvoll - eine einmalige ist danach
     * erledigt. Ohne Strategie oder ohne Kreis bleibt alles, wie es ist.
     */
    protected function rotateResponsibility(): void
    {
        if (! $this->rotation_strategy) {
            return;
        }

        $candidates = $this->assignees()->get();

        if ($candidates->isEmpty()) {
            return;
        }

        $next = $this->rotation_strategy->strategy()->next($this, $candidates);

        if ($next) {
            $this->assigned_to = $next->id;
        }
    }

    /**
     * Ein vorangestellter Herkunftsverweis wie "FamilyNetwork#1", sofern der
     * Titel mit einem solchen beginnt und danach noch etwas folgt.
     *
     * Der Gehirn-Agent stellt seinen Aufgaben solche Verweise voran. In der
     * Liste wuerden sie den sichtbaren Teil des Titels auffressen, deshalb
     * werden sie fuer die Anzeige abgetrennt. Am gespeicherten Titel aendert
     * sich nichts - er bleibt die Wahrheit fuer API und Suche.
     */
    protected function titleReference(): Attribute
    {
        return Attribute::get(fn () => $this->splitTitle()[0]);
    }

    /** Der Titel ohne den vorangestellten Verweis. */
    protected function displayTitle(): Attribute
    {
        return Attribute::get(fn () => $this->splitTitle()[1]);
    }

    /**
     * @return array{0: ?string, 1: string}
     */
    private function splitTitle(): array
    {
        $title = (string) $this->title;

        if (preg_match('/^([A-Za-z][A-Za-z0-9_.-]*#\d+)\s*[.\-–—:]?\s+(\S.*)$/u', $title, $matches) === 1) {
            return [$matches[1], trim($matches[2])];
        }

        return [null, $title];
    }

    /**
     * Kurzform fuer die Zeile: nur Takt und Wochentage, ohne Uhrzeiten und
     * Zeitzone. Die vollstaendige Fassung steht in der Detailansicht.
     */
    public function recurrenceShort(): ?string
    {
        if (! $this->isRecurring()) {
            return null;
        }

        $rule = $this->recurrence_rule;
        $frequency = $rule['frequency'] ?? null;
        $label = $this->frequencyLabel($frequency, (int) ($rule['interval'] ?? 1));

        if ($label === null) {
            return null;
        }

        if ($frequency === 'weekly' && ! empty($rule['weekdays'])) {
            return $label.', '.$this->weekdayList($rule['weekdays']);
        }

        return $label;
    }

    /**
     * ISO-Wochentage (1 = Mo) als lokalisierte Kurznamen in Kalenderreihenfolge.
     */
    protected function weekdayList(array $weekdays): string
    {
        $weekdays = array_filter(
            array_unique(array_map('intval', $weekdays)),
            fn (int $iso) => $iso >= 1 && $iso <= 7
        );
        sort($weekdays);

        return $this->joinList(array_map(fn (int $iso) => self::weekdayName($iso), $weekdays));
    }

    /**
     * Kurzname eines ISO-Wochentags (1 = Mo) in der aktiven Sprache.
     */
    public static function weekdayName(int $iso): string
    {
        // Der 1.1.2024 ist ein Montag und dient nur als Bezugspunkt.
        return Carbon::create(2024, 1, $iso)->locale(app()->getLocale())->isoFormat('dd');
    }

    protected function joinList(array $items): string
    {
        return Arr::join($items, ', ', ' '.__('and').' ');
    }

    /**
     * "Taeglich" bei Intervall 1, sonst "Alle N Tage".
     */
    protected function frequencyLabel(?string $frequency, int $interval): ?string
    {
        // Literale Keys, damit der Abdeckungstest sie findet.
        $labels = [
            'hourly' => [__('Hourly'), __('Every :count hours', ['count' => $interval])],
            'daily' => [__('Daily'), __('Every :count days', ['count' => $interval])],
            'weekly' => [__('Weekly'), __('Every :count weeks', ['count' => $interval])],
            'monthly' => [__('Monthly'), __('Every :count months', ['count' => $interval])],
        ];

        if (! isset($labels[$frequency])) {
            return null;
        }

        [$singular, $plural] = $labels[$frequency];

        return $interval <= 1 ? $singular : $plural;
    }

    public function isHandledAt($date): bool
    {
        $timezone = $this->recurrence_timezone ?: config('app.timezone', 'UTC');
        $plannedAt = Carbon::parse($date, $timezone)->setTimezone('UTC');

        return $this->completions->contains(function ($completion) use ($plannedAt) {
            return $completion->planned_at->equalTo($plannedAt);
        });
    }

    public function isSkippedAt($date): bool
    {
        $timezone = $this->recurrence_timezone ?: config('app.timezone', 'UTC');
        $plannedAt = Carbon::parse($date, $timezone)->setTimezone('UTC');

        return $this->completions->contains(function ($completion) use ($plannedAt) {
            return $completion->planned_at->equalTo($plannedAt) && $completion->is_skipped;
        });
    }

    public function complete($plannedAt = null, ?User $by = null)
    {
        $timezone = $this->recurrence_timezone ?: config('app.timezone', 'UTC');
        $plannedAt = $plannedAt ? Carbon::parse($plannedAt, $timezone)->setTimezone('UTC') : ($this->due_at ?: now());

        // Jede Erledigung landet in der Historie, auch die einer einmaligen Aufgabe.
        // Ohne ausdrueckliche Angabe gilt der Besitzer als Erlediger.
        $this->completions()->updateOrCreate(
            ['planned_at' => $plannedAt],
            ['completed_at' => now(), 'is_skipped' => false, 'completed_by' => $by?->id ?? $this->user_id]
        );

        if ($this->isRecurring()) {
            // Update due_at to the next uncompleted occurrence
            $this->due_at = $this->calculateNextDueDate($plannedAt);
            $this->rotateResponsibility();
        } else {
            $this->completed_at = now();
        }

        $this->save();
    }

    /**
     * Gegenstueck zu complete().
     *
     * due_at wird ausschliesslich zurueckgedreht, nie vorgespult: sonst
     * wuerde das Zuruecknehmen eines ausser der Reihe erledigten Termins die
     * ganze Serie in die Zukunft schieben.
     */
    public function uncomplete($plannedAt = null): void
    {
        $timezone = $this->recurrence_timezone ?: config('app.timezone', 'UTC');
        $plannedAt = $plannedAt ? Carbon::parse($plannedAt, $timezone)->setTimezone('UTC') : ($this->due_at ?: now());

        // Uebersprungene Termine bleiben unberuehrt - sie sind nicht erledigt.
        $this->completions()
            ->where('planned_at', $plannedAt)
            ->where('is_skipped', false)
            ->delete();

        if ($this->isRecurring()) {
            if (! $this->due_at || $this->due_at->greaterThan($plannedAt)) {
                $this->due_at = $plannedAt;
            }
        } else {
            $this->completed_at = null;
        }

        $this->save();

        // isHandledAt() liest die geladene Sammlung. Ohne das Verwerfen luege
        // die Anzeige im selben Aufruf weiter.
        $this->unsetRelation('completions');
    }

    public function skip($plannedAt)
    {
        $timezone = $this->recurrence_timezone ?: config('app.timezone', 'UTC');
        $plannedAt = Carbon::parse($plannedAt, $timezone)->setTimezone('UTC');

        if ($this->isRecurring()) {
            $this->completions()->updateOrCreate(
                ['planned_at' => $plannedAt],
                ['is_skipped' => true, 'completed_at' => null]
            );

            // If we skipped the current due_at, we should move to the next one
            if ($this->due_at && $this->due_at->equalTo($plannedAt)) {
                $this->due_at = $this->calculateNextDueDate($plannedAt);
                $this->save();
            }
        }
    }

    public function getOccurrences($start, $end)
    {
        $timezone = $this->recurrence_timezone ?: config('app.timezone', 'UTC');
        $occurrences = collect();
        $start = Carbon::parse($start, $timezone)->setTimezone('UTC');
        $end = Carbon::parse($end, $timezone)->setTimezone('UTC');

        if (! $this->isRecurring()) {
            if (! $this->due_at) {
                // Task without date
                $occurrences->push([
                    'task' => $this,
                    'planned_at' => null,
                    'is_completed' => false,
                ]);
            } elseif ($this->due_at->isBefore($start)) {
                if (! $this->completed_at) {
                    // Overdue non-recurring
                    $occurrences->push([
                        'task' => $this,
                        'planned_at' => $this->due_at,
                        'is_completed' => false,
                    ]);
                }
            } elseif ($this->due_at->between($start, $end) || $this->due_at->isAfter($end)) {
                // Planned for future (within or after window)
                $occurrences->push([
                    'task' => $this,
                    'planned_at' => $this->due_at,
                    'is_completed' => $this->completed_at !== null,
                ]);
            }

            return $occurrences;
        }

        // Recurring logic
        $current = $this->due_at ? clone $this->due_at : $this->calculateNextDueDate(now()->subMinutes(1));

        if (! $current) {
            return $occurrences;
        }

        $tempDue = clone $current;
        // Sicherheitsgrenze gegen Endlosschleifen. Die alten festen 100 haben
        // schon bei einer stuendlichen Aufgabe ueber sieben Tage ein Drittel der
        // Termine stillschweigend verschluckt (168 erwartet, 100 geliefert).
        $limit = (int) config('tasks.max_occurrences_per_task', 750);

        // If the current due_at is before our window, it's overdue
        if ($tempDue->isBefore($start)) {
            // Es ist überfällig. Wir zeigen es an.
            $occurrences->push([
                'task' => $this,
                'planned_at' => clone $tempDue,
                'is_completed' => false, // Da es due_at ist, ist es per Def. nicht erledigt
            ]);
            // Dann gehen wir zum nächsten
            $tempDue = $this->calculateNextDueDate($tempDue);
        }

        while ($tempDue && $tempDue->isBefore($end) && $limit > 0) {
            $occurrences->push([
                'task' => $this,
                'planned_at' => clone $tempDue,
                'is_completed' => $this->isHandledAt($tempDue),
            ]);

            $tempDue = $this->calculateNextDueDate($tempDue);
            $limit--;
        }

        return $occurrences;
    }

    public function calculateNextDueDate($from = null)
    {
        if (! $this->isRecurring()) {
            return null;
        }

        $rule = $this->recurrence_rule;
        $frequency = $rule['frequency'] ?? 'daily';
        $interval = $rule['interval'] ?? 1;
        $times = $rule['times'] ?? [];
        $weekdays = $rule['weekdays'] ?? []; // Array of integers 1 (Mon) to 7 (Sun)

        $timezone = $this->recurrence_timezone ?: config('app.timezone', 'UTC');

        // Wir arbeiten in der lokalen Zeitzone für die Berechnung
        $currentDue = $from ? Carbon::parse($from) : ($this->due_at ? clone $this->due_at : now());
        $currentDue->setTimezone($timezone);

        if (! empty($times)) {
            sort($times);
            $currentTimeStr = $currentDue->format('H:i');

            // Find the next time on the same day
            $nextTime = null;
            foreach ($times as $time) {
                if ($time > $currentTimeStr) {
                    $nextTime = $time;
                    break;
                }
            }

            if ($nextTime) {
                // There is a later time today
                [$hour, $minute] = explode(':', $nextTime);
                $result = $currentDue->copy()->setTime((int) $hour, (int) $minute);

                return $result->setTimezone('UTC');
            } else {
                // No more times today, move to next interval day
                if ($frequency === 'weekly' && ! empty($weekdays)) {
                    $nextDue = $currentDue->copy()->addDay();
                    $limit = 7;
                    while (! in_array($nextDue->dayOfWeekIso, $weekdays) && $limit > 0) {
                        $nextDue->addDay();
                        $limit--;
                    }
                } else {
                    $nextDue = $this->addInterval($currentDue, $frequency, $interval);
                }

                [$hour, $minute] = explode(':', $times[0]);
                $result = $nextDue->copy()->setTime((int) $hour, (int) $minute);

                return $result->setTimezone('UTC');
            }
        }

        // No specific times, just add interval
        if ($frequency === 'weekly' && ! empty($weekdays)) {
            $nextDue = $currentDue->copy()->addDay();
            $limit = 7;
            while (! in_array($nextDue->dayOfWeekIso, $weekdays) && $limit > 0) {
                $nextDue->addDay();
                $limit--;
            }

            return $nextDue->setTimezone('UTC');
        }

        return $this->addInterval($currentDue, $frequency, $interval)->setTimezone('UTC');
    }

    protected function addInterval($date, $frequency, $interval)
    {
        $newDate = clone $date;
        switch ($frequency) {
            case 'hourly':
                $newDate->addHours($interval);
                break;
            case 'daily':
                $newDate->addDays($interval);
                break;
            case 'weekly':
                $newDate->addWeeks($interval);
                break;
            case 'monthly':
                $newDate->addMonths($interval);
                break;
            default:
                $newDate->addDays($interval);
        }

        return $newDate;
    }
}
